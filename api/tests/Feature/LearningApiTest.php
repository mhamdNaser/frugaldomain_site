<?php

namespace Tests\Feature;

use App\Modules\Learning\database\seeders\LearningCurriculumSeeder;
use App\Modules\Learning\Models\LearningCourse;
use App\Modules\Learning\Models\LearningLesson;
use App\Modules\Learning\Models\LearningTranslation;
use App\Modules\Learning\Services\CourseTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Mail;
use App\Modules\Account\Mail\EmailVerificationCode;
use App\Modules\User\Models\User;
use Tests\TestCase;

class LearningApiTest extends TestCase
{
    use RefreshDatabase;

    /** Lesson content is for signed-in members who confirmed their email. */
    private function signIn(bool $verified = true): User
    {
        $user = User::unguarded(fn () => User::create([
            'name' => 'Member', 'first_name' => 'Member', 'email' => 'member@example.com', 'password' => bcrypt('secret-password'),
            'email_verified_at' => $verified ? now() : null,
        ]));
        Sanctum::actingAs($user);

        return $user;
    }

    private function document(array $lessonOverrides = []): array
    {
        return [
            'format' => 'frugal-course@1',
            'category' => ['slug' => 'cybersecurity', 'name' => 'Cybersecurity', 'color' => '#0891b2'],
            'course' => ['slug' => 'demo', 'title' => 'Demo course', 'level' => 'beginner', 'language' => 'en', 'status' => 'published'],
            'stages' => [[
                'slug' => 'stage-one', 'title' => 'Stage one', 'code' => '100-160',
                'units' => [[
                    'slug' => 'unit-one', 'title' => 'Unit one',
                    'lessons' => [
                        array_merge([
                            'slug' => 'first', 'title' => 'First lesson', 'status' => 'published',
                            'blocks' => [
                                ['type' => 'text', 'markdown' => '## Hello'],
                                ['type' => 'animation', 'kind' => 'flow', 'data' => [
                                    'nodes' => [['id' => 'a', 'label' => 'A']],
                                    'steps' => [['at' => 'a', 'caption' => 'Here']],
                                ], 'unknown_field' => 'dropped'],
                            ],
                        ], $lessonOverrides),
                        ['slug' => 'second', 'title' => 'Second lesson', 'status' => 'draft'],
                        ['slug' => 'third', 'title' => 'Third lesson', 'status' => 'published', 'blocks' => [['type' => 'divider']]],
                    ],
                ]],
            ]],
        ];
    }

    public function test_import_builds_the_tree_and_the_public_api_serves_it(): void
    {
        app(CourseTransfer::class)->import($this->document());

        $this->getJson('/api/learn/categories')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'cybersecurity')
            ->assertJsonPath('data.0.courses_count', 1);

        $this->getJson('/api/learn/courses?category=cybersecurity')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'demo')
            ->assertJsonPath('data.0.lessons_count', 3)
            ->assertJsonPath('data.0.published_lessons_count', 2);

        $this->getJson('/api/learn/courses/demo')
            ->assertOk()
            ->assertJsonPath('data.stages.0.code', '100-160')
            ->assertJsonPath('data.stages.0.units.0.lessons.1.available', false);
    }

    public function test_visitors_see_a_lesson_preview_but_not_its_content(): void
    {
        app(CourseTransfer::class)->import($this->document(['summary' => 'What it teaches', 'objectives' => ['Explain things']]));

        // Courses and the syllabus stay public.
        $this->getJson('/api/learn/courses/demo')->assertOk();

        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertOk()
            ->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.title', 'First lesson')
            ->assertJsonPath('data.summary', 'What it teaches')
            ->assertJsonPath('data.objectives.0', 'Explain things')
            ->assertJsonPath('data.blocks', []);

        $this->signIn();
        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertOk()
            ->assertJsonPath('data.locked', false)
            ->assertJsonCount(2, 'data.blocks');
    }

    public function test_an_unconfirmed_email_keeps_the_lesson_locked_until_the_code_is_entered(): void
    {
        Mail::fake();
        app(CourseTransfer::class)->import($this->document());
        $this->signIn(verified: false);

        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.lock_reason', 'verify_email')
            ->assertJsonPath('data.blocks', []);

        $this->postJson('/api/account/email/send-code')->assertOk();
        $code = null;
        Mail::assertSent(EmailVerificationCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/account/email/verify', ['code' => $wrong])->assertStatus(422);
        $this->postJson('/api/account/email/verify', ['code' => $code])->assertOk()->assertJsonPath('email_verified', true);

        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertJsonPath('data.locked', false)
            ->assertJsonCount(2, 'data.blocks');
    }

    public function test_members_progress_is_kept_per_course(): void
    {
        app(CourseTransfer::class)->import($this->document());
        $this->getJson('/api/learn/courses/demo/progress')->assertUnauthorized();
        $this->signIn();

        // A draft or unknown slug is ignored; marking twice is harmless.
        $this->postJson('/api/learn/courses/demo/progress', ['lessons' => ['first', 'third', 'second', 'nope'], 'done' => true])
            ->assertOk()->assertJsonCount(2, 'data.completed');
        $this->postJson('/api/learn/courses/demo/progress', ['lessons' => ['first'], 'done' => true])->assertOk();
        $this->getJson('/api/learn/courses/demo/lessons/first')->assertJsonPath('data.completed', true);

        $this->postJson('/api/learn/courses/demo/progress', ['lessons' => ['first'], 'done' => false])
            ->assertOk()->assertJsonPath('data.completed', ['third']);
    }

    public function test_lessons_link_to_published_neighbours_and_drafts_are_hidden(): void
    {
        app(CourseTransfer::class)->import($this->document());
        $this->signIn();

        $lesson = $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertOk()
            ->assertJsonPath('data.previous', null)
            ->assertJsonPath('data.next.slug', 'third')
            ->assertJsonPath('data.total', 2)
            ->json('data');

        $this->assertArrayNotHasKey('unknown_field', $lesson['blocks'][1]);
        $this->getJson('/api/learn/courses/demo/lessons/second')->assertNotFound();
    }

    public function test_draft_courses_are_not_public(): void
    {
        $document = $this->document();
        $document['course']['status'] = 'draft';
        app(CourseTransfer::class)->import($document);

        $this->getJson('/api/learn/courses')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/learn/courses/demo')->assertNotFound();
    }

    public function test_invalid_blocks_are_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(CourseTransfer::class)->import($this->document([
            'blocks' => [['type' => 'quiz', 'questions' => [['question' => 'Q?', 'options' => ['only one']]]]],
        ]));
    }

    public function test_fill_mode_never_overwrites_edited_lessons(): void
    {
        $transfer = app(CourseTransfer::class);
        $transfer->import($this->document());

        LearningLesson::where('slug', 'first')->first()->update([
            'blocks' => [['id' => 'x', 'type' => 'text', 'markdown' => 'Edited in the dashboard']],
        ]);

        $transfer->import($this->document(), 'fill');

        $this->assertSame('Edited in the dashboard', LearningLesson::where('slug', 'first')->first()->blocks[0]['markdown']);
        $this->assertSame(1, LearningCourse::count());
    }

    public function test_fill_mode_replaces_a_review_pointer_with_a_written_lesson(): void
    {
        $transfer = app(CourseTransfer::class);
        $transfer->import($this->document([
            'blocks' => [['id' => 'review', 'type' => 'callout', 'variant' => 'info', 'markdown' => 'See the other lesson.']],
        ]));

        // A pointer seeded as a draft (its target was not written yet) is published later.
        LearningLesson::where('slug', 'first')->update(['status' => 'draft']);
        $pointer = ['id' => 'review', 'type' => 'callout', 'variant' => 'info', 'markdown' => 'Now written.'];
        $transfer->import($this->document(['status' => 'published', 'blocks' => [$pointer]]), 'fill');
        $this->assertSame('published', LearningLesson::where('slug', 'first')->first()->status);

        $transfer->import($this->document(), 'fill');

        $this->assertSame('## Hello', LearningLesson::where('slug', 'first')->first()->blocks[0]['markdown']);
    }

    public function test_export_round_trips(): void
    {
        $transfer = app(CourseTransfer::class);
        $course = $transfer->import($this->document());
        $exported = $transfer->export($course);

        $this->assertSame('frugal-course@1', $exported['format']);
        $this->assertCount(3, $exported['stages'][0]['units'][0]['lessons']);

        $transfer->import($exported, 'replace');
        $this->assertSame(3, LearningLesson::count());
    }

    public function test_arabic_is_served_when_asked_for_and_falls_back_to_english(): void
    {
        $document = $this->document([
            'title_ar' => 'الدرس الأول',
            'summary_ar' => 'ملخص',
            'blocks_ar' => [['id' => 'a', 'type' => 'text', 'markdown' => '## مرحبا']],
        ]);
        $document['course']['title_ar'] = 'دورة تجريبية';
        app(CourseTransfer::class)->import($document);
        $this->signIn();

        $this->getJson('/api/learn/courses/demo/lessons/first', ['X-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.title', 'الدرس الأول')
            ->assertJsonPath('data.content_language', 'ar')
            ->assertJsonPath('data.blocks.0.markdown', '## مرحبا')
            ->assertJsonPath('data.course.title', 'دورة تجريبية')
            ->assertJsonPath('data.next.title', 'Third lesson');

        // No Arabic content: the English lesson is served, and said to be.
        $this->getJson('/api/learn/courses/demo/lessons/third', ['X-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.content_language', 'en')
            ->assertJsonPath('data.title', 'Third lesson');

        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertJsonPath('data.title', 'First lesson')
            ->assertJsonPath('data.content_language', 'en');

        $this->getJson('/api/learn/courses/demo', ['X-Language' => 'ar'])
            ->assertJsonPath('data.stages.0.units.0.lessons.0.has_ar', true)
            ->assertJsonPath('data.stages.0.units.0.lessons.2.has_ar', false);
    }

    public function test_extra_locales_are_served_from_translations_and_fall_back_to_english(): void
    {
        app(CourseTransfer::class)->import($this->document());
        $this->signIn();
        $course = LearningCourse::where('slug', 'demo')->first();
        $first = LearningLesson::where('slug', 'first')->first();
        $third = LearningLesson::where('slug', 'third')->first();

        LearningTranslation::create(['model_type' => 'course', 'model_id' => $course->id, 'locale' => 'tr', 'fields' => ['title' => 'Demo kurs']]);
        LearningTranslation::create(['model_type' => 'category', 'model_id' => $course->category_id, 'locale' => 'tr', 'fields' => ['name' => 'Siber güvenlik']]);
        LearningTranslation::create([
            'model_type' => 'lesson', 'model_id' => $first->id, 'locale' => 'tr',
            'fields' => ['title' => 'Birinci ders', 'summary' => 'Özet'],
            'blocks' => [['id' => 'a', 'type' => 'text', 'markdown' => '## Merhaba']],
        ]);
        // A title but no body: the title is translated, the content stays English.
        LearningTranslation::create(['model_type' => 'lesson', 'model_id' => $third->id, 'locale' => 'tr', 'fields' => ['title' => 'Üçüncü ders']]);

        $this->getJson('/api/learn/courses/demo/lessons/first', ['X-Language' => 'tr'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Birinci ders')
            ->assertJsonPath('data.summary', 'Özet')
            ->assertJsonPath('data.content_language', 'tr')
            ->assertJsonPath('data.blocks.0.markdown', '## Merhaba')
            ->assertJsonPath('data.course.title', 'Demo kurs')
            ->assertJsonPath('data.course.category.name', 'Siber güvenlik')
            ->assertJsonPath('data.next.title', 'Üçüncü ders');

        $this->getJson('/api/learn/courses/demo/lessons/third', ['X-Language' => 'tr'])
            ->assertJsonPath('data.title', 'Üçüncü ders')
            ->assertJsonPath('data.content_language', 'en');

        // Only a translated body makes a language one the lesson is written (and indexed) in.
        $this->assertContains('tr', $this->getJson('/api/learn/courses/demo/lessons/first')->json('data.locales'));
        $this->assertNotContains('tr', $this->getJson('/api/learn/courses/demo/lessons/third')->json('data.locales'));
        $sitemap = $this->get('/api/learn/sitemap.xml')->getContent();
        $this->assertStringContainsString('<loc>https://frugaldomain.site/tr/learn/demo</loc>', $sitemap);
        $this->assertStringContainsString('<loc>https://frugaldomain.site/tr/learn/demo/first</loc>', $sitemap);
        $this->assertStringNotContainsString('/tr/learn/demo/third<', $sitemap);
        $this->assertStringNotContainsString('/hi/learn/demo/first<', $sitemap);

        $this->getJson('/api/learn/courses/demo', ['X-Language' => 'tr'])
            ->assertJsonPath('data.title', 'Demo kurs')
            ->assertJsonPath('data.stages.0.title', 'Stage one')
            ->assertJsonPath('data.stages.0.units.0.lessons.0.title', 'Birinci ders')
            ->assertJsonPath('data.stages.0.units.0.lessons.1.title', 'Second lesson');

        // Another extra locale, and an unknown one, get English.
        $this->getJson('/api/learn/courses/demo/lessons/first', ['X-Language' => 'hi'])
            ->assertJsonPath('data.title', 'First lesson')
            ->assertJsonPath('data.content_language', 'en');
        $this->getJson('/api/learn/courses/demo', ['X-Language' => 'xx'])
            ->assertJsonPath('data.title', 'Demo course');
    }

    public function test_fill_mode_adds_arabic_to_existing_lessons(): void
    {
        $transfer = app(CourseTransfer::class);
        $transfer->import($this->document());

        $transfer->import($this->document([
            'title_ar' => 'الدرس الأول',
            'blocks_ar' => [['id' => 'a', 'type' => 'text', 'markdown' => 'نص']],
        ]), 'fill');

        $lesson = LearningLesson::where('slug', 'first')->first();
        $this->assertSame('الدرس الأول', $lesson->title_ar);
        $this->assertSame('نص', $lesson->blocks_ar[0]['markdown']);
    }

    public function test_admin_routes_require_authentication(): void
    {
        $this->getJson('/api/admin/learn/courses')->assertUnauthorized();
        $this->postJson('/api/admin/learn/import', [])->assertUnauthorized();
    }

    public function test_the_shipped_curriculum_seeds_and_is_idempotent(): void
    {
        $this->seed(LearningCurriculumSeeder::class);
        $courses = LearningCourse::count();
        $lessons = LearningLesson::count();

        $this->assertSame(10, $courses);
        $this->assertSame(655, $lessons);
        $this->assertGreaterThan(0, LearningLesson::where('status', 'published')->count());

        $this->seed(LearningCurriculumSeeder::class);
        $this->assertSame($lessons, LearningLesson::count());
    }

    public function test_the_sitemap_lists_written_lessons_in_both_languages_only(): void
    {
        $this->seed(LearningCurriculumSeeder::class);

        $response = $this->get('/api/learn/sitemap.xml');
        $response->assertOk();
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));
        $xml = $response->getContent();

        $site = 'https://frugaldomain.site';
        // A course, and a written lesson with its Arabic twin and hreflang pair.
        $this->assertStringContainsString("<loc>{$site}/learn/networking-foundations-ccna</loc>", $xml);
        $this->assertStringContainsString("<loc>{$site}/learn/networking-foundations-ccna/tcp-udp-icmp-and-arp</loc>", $xml);
        $this->assertStringContainsString("<loc>{$site}/ar/learn/networking-foundations-ccna/tcp-udp-icmp-and-arp</loc>", $xml);
        $this->assertStringContainsString('hreflang="x-default"', $xml);
        // A review pointer (published, but thin) and an unwritten lesson are left out.
        $this->assertStringNotContainsString('/learn/networking-foundations-ccna/networking-fundamentals<', $xml);
        // With the whole curriculum written there may be no draft left to check.
        if ($draft = LearningLesson::where('status', 'draft')->first()) {
            $this->assertStringNotContainsString("/{$draft->slug}<", $xml);
        }

        $this->assertNotFalse(simplexml_load_string($xml));
    }

    /** A course whose two published lessons each have an exam. */
    private function examCourse(): void
    {
        $quiz = fn (array $questions) => [['type' => 'text', 'markdown' => 'Read me'], ['type' => 'quiz', 'questions' => $questions]];
        $doc = $this->document(['blocks' => $quiz([
            ['question' => 'Pick B', 'options' => ['A', 'B'], 'answer' => 1, 'explanation' => 'B is right'],
            ['question' => 'Pick A and C', 'options' => ['A', 'B', 'C'], 'answer' => [0, 2]],
        ])]);
        $doc['stages'][0]['units'][0]['lessons'][2]['blocks'] = $quiz([
            ['question' => 'Pick A', 'options' => ['A', 'B'], 'answer' => 0],
        ]);
        app(CourseTransfer::class)->import($doc);
    }

    public function test_the_exam_is_separate_from_the_lesson_and_its_answers_are_hidden_until_submitted(): void
    {
        $this->examCourse();
        $this->signIn();

        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertOk()
            ->assertJsonCount(1, 'data.blocks')
            ->assertJsonCount(2, 'data.exam.questions')
            ->assertJsonPath('data.exam.attempt', null)
            ->assertJsonPath('data.exam.questions.1.multiple', true)
            ->assertJsonMissingPath('data.exam.questions.0.answer')
            ->assertJsonMissingPath('data.exam.questions.0.explanation');
    }

    public function test_an_exam_answer_is_locked_after_the_first_submission(): void
    {
        $this->examCourse();
        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1, [0, 2]]])->assertUnauthorized();
        $this->signIn();

        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1]])->assertStatus(422);
        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1, [2, 0]]])
            ->assertCreated()
            ->assertJsonPath('data.attempt.score', 2)
            ->assertJsonPath('data.attempt.total', 2)
            ->assertJsonPath('data.questions.0.explanation', 'B is right');

        // A second attempt, even a different one, is refused and the first stands.
        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [0, [1]]])->assertStatus(409);
        $this->assertSame(1, \DB::table('learning_exam_attempts')->count());
        $this->getJson('/api/learn/courses/demo/lessons/first')
            ->assertJsonPath('data.exam.attempt.score', 2)
            ->assertJsonPath('data.exam.attempt.answers', [1, [0, 2]])
            ->assertJsonPath('data.exam.questions.0.answer', 1);
    }

    public function test_the_course_is_complete_only_after_every_lesson_exam(): void
    {
        $this->examCourse();
        $this->signIn();

        // Reading every lesson is not enough.
        $this->postJson('/api/learn/courses/demo/progress', ['lessons' => ['first', 'third'], 'done' => true])
            ->assertOk()
            ->assertJsonPath('data.course_completed', false)
            ->assertJsonPath('data.exams_required', 2);
        $this->getJson('/api/learn/courses/demo/certificate')->assertForbidden();

        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1, [0]]])->assertCreated();
        $this->getJson('/api/learn/courses/demo/progress')
            ->assertJsonPath('data.course_completed', false)
            ->assertJsonPath('data.exams.first.score', 1);
        $this->getJson('/api/learn/courses/demo/certificate')->assertForbidden();

        $this->postJson('/api/learn/courses/demo/lessons/third/exam', ['answers' => [0]])->assertCreated();
        $this->getJson('/api/learn/courses/demo/progress')
            ->assertJsonPath('data.course_completed', true)
            ->assertJsonPath('data.score', 67);
        $this->getJson('/api/learn/courses/demo/certificate')
            ->assertOk()
            ->assertJsonPath('data.name', 'Member')
            ->assertJsonPath('data.course', 'Demo course')
            ->assertJsonPath('data.score', 67);
    }

    public function test_a_submitted_exam_comes_back_in_the_language_it_was_taken_in(): void
    {
        app(CourseTransfer::class)->import($this->document([
            'blocks' => [['type' => 'quiz', 'questions' => [['question' => 'Pick B', 'options' => ['A', 'B'], 'answer' => 1]]]],
            'title_ar' => 'الدرس الأول',
            'blocks_ar' => [['type' => 'quiz', 'questions' => [['question' => 'اختر ب', 'options' => ['أ', 'ب'], 'answer' => 1]]]],
        ]));
        $this->signIn();

        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1]], ['X-Language' => 'ar'])
            ->assertCreated()
            ->assertJsonPath('data.questions.0.question', 'اختر ب')
            ->assertJsonPath('data.attempt.score', 1);
    }

    public function test_admins_see_learners_progress_and_can_reset_it(): void
    {
        $this->examCourse();
        $learner = $this->signIn();
        $this->postJson('/api/learn/courses/demo/progress', ['lessons' => ['first'], 'done' => true])->assertOk();
        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [1, [0, 2]]])->assertCreated();
        $this->postJson('/api/learn/courses/demo/lessons/third/exam', ['answers' => [1]])->assertCreated();

        // Members cannot see or reset anyone's progress.
        $this->getJson('/api/admin/learn/learners')->assertForbidden();
        $this->deleteJson("/api/admin/learn/learners/{$learner->id}/courses/1")->assertForbidden();

        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $admin = User::unguarded(fn () => User::create([
            'name' => 'Admin', 'first_name' => 'Admin', 'email' => 'admin@example.com', 'password' => bcrypt('secret-password'), 'email_verified_at' => now(),
        ]));
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $courseId = LearningCourse::where('slug', 'demo')->value('id');
        $this->getJson('/api/admin/learn/learners')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $learner->id)
            ->assertJsonPath('data.0.lessons_done', 2)
            ->assertJsonPath('data.0.lessons_total', 2)
            ->assertJsonPath('data.0.exams_taken', 2)
            ->assertJsonPath('data.0.exams_required', 2)
            ->assertJsonPath('data.0.score', 67)
            ->assertJsonPath('data.0.completed', true);
        $this->getJson('/api/admin/learn/learners?search=nobody')->assertJsonCount(0, 'data');

        $this->deleteJson("/api/admin/learn/learners/{$learner->id}/courses/{$courseId}")
            ->assertOk()
            ->assertJsonPath('data.lessons', 1)
            ->assertJsonPath('data.exams', 2);
        $this->getJson('/api/admin/learn/learners')->assertJsonCount(0, 'data');

        // The learner starts over: the exam can be taken again.
        Sanctum::actingAs($learner);
        $this->getJson('/api/learn/courses/demo/progress')->assertJsonPath('data.course_completed', false)->assertJsonPath('data.completed', []);
        $this->postJson('/api/learn/courses/demo/lessons/first/exam', ['answers' => [0, [1]]])->assertCreated();
    }
}
