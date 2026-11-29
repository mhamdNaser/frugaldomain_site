<?php

namespace App\Modules\Learning\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Learning\Models\LearningCategory;
use App\Modules\Learning\Models\LearningCourse;
use App\Modules\Learning\Models\LearningLesson;
use App\Modules\Learning\Models\LearningMedia;
use App\Modules\Learning\Models\LearningTranslation;
use App\Modules\Learning\Services\LearningPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The public side of the learning platform. Only active categories and
 * published courses are visible; a draft lesson appears in a syllabus as a
 * locked title ("coming soon") but its content is never served.
 */
class LearnController extends Controller
{
    public function __construct(private LearningPresenter $presenter)
    {
    }

    public function categories()
    {
        $categories = LearningCategory::query()
            ->where('status', 'active')
            ->withCount(['courses' => fn ($q) => $q->where('status', 'published')])
            ->orderBy('ordering')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $categories->map(fn ($category) => $this->presenter->category($category))->values(),
        ]);
    }

    public function courses(Request $request)
    {
        $courses = $this->publishedCourses()
            ->with('category')
            ->withCount([
                'stages',
                'lessons',
                'lessons as published_lessons_count' => fn ($q) => $q->where('status', 'published'),
            ])
            ->when($request->query('category'), function ($query, $slug) {
                $query->whereHas('category', fn ($q) => $q->where('slug', $slug));
            })
            ->orderByDesc('is_featured')
            ->orderBy('ordering')
            ->orderBy('title')
            ->get();

        return response()->json([
            'data' => $courses->map(fn ($course) => $this->presenter->courseCard($course))->values(),
        ]);
    }

    public function course(string $slug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $this->presenter->courseDetail($course)]);
    }

    public function lesson(Request $request, string $slug, string $lessonSlug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();
        $lesson = LearningLesson::query()
            ->where('course_id', $course->id)
            ->where('slug', $lessonSlug)
            ->where('status', 'published')
            ->firstOrFail();

        $data = $this->presenter->lesson($lesson, $course);

        // Courses and their syllabi are public; a lesson's content is for
        // signed-in members. A visitor (and a search engine) still gets the
        // title, summary, objectives and the place in the course, so the page
        // can show what the lesson teaches and ask them to sign in.
        // A member must also have confirmed their email with the code.
        $user = $request->user('sanctum');
        $data['lock_reason'] = ! $user ? 'sign_in' : ($user->email_verified_at ? null : 'verify_email');
        $data['locked'] = $data['lock_reason'] !== null;
        $data['completed'] = $user && DB::table('learning_lesson_progress')
            ->where('user_id', $user->id)->where('lesson_id', $lesson->id)->exists();
        // The quiz blocks become the lesson's exam, shown in its own tab. The
        // answers stay on the server until the member has submitted.
        $questions = self::examQuestions($data['blocks']);
        $data['blocks'] = array_values(array_filter($data['blocks'], fn ($b) => ($b['type'] ?? null) !== 'quiz'));
        $attempt = $user ? $this->attemptOf($user->id, $lesson->id) : null;
        $data['exam'] = $data['locked'] ? null : [
            'questions' => $attempt ? $questions : array_map(
                fn ($q) => ['question' => $q['question'], 'options' => $q['options'], 'multiple' => is_array($q['answer'])],
                $questions,
            ),
            'attempt' => $attempt,
        ];
        if ($data['locked']) {
            $data['blocks'] = [];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Grades and stores a member's only attempt at a lesson's exam. Graded
     * against the English lesson: translations keep the questions and options in its order.
     */
    public function submitExam(Request $request, string $slug, string $lessonSlug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();
        $lesson = LearningLesson::query()
            ->where('course_id', $course->id)->where('slug', $lessonSlug)->where('status', 'published')
            ->firstOrFail();
        $user = $request->user();
        abort_unless($user->email_verified_at, 403, 'Confirm your email first.');

        $questions = self::examQuestions($lesson->blocks ?? []);
        abort_if(! $questions, 404, 'This lesson has no exam.');
        if ($this->attemptOf($user->id, $lesson->id)) {
            return response()->json(['message' => 'This exam has already been submitted.'], 409);
        }

        $input = $request->validate([
            'answers' => ['required', 'array', 'size:'.count($questions)],
            'answers.*' => ['present'],
        ]);
        $answers = [];
        $score = 0;
        foreach ($questions as $i => $question) {
            $picked = self::answerSet($input['answers'][$i] ?? []);
            $answers[] = is_array($question['answer']) ? $picked : ($picked[0] ?? null);
            $score += $picked === self::answerSet($question['answer']) ? 1 : 0;
        }

        try {
            DB::table('learning_exam_attempts')->insert([
                'user_id' => $user->id, 'lesson_id' => $lesson->id, 'answers' => json_encode($answers),
                'score' => $score, 'total' => count($questions), 'submitted_at' => now(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Two submissions raced: the first one stands.
            return response()->json(['message' => 'This exam has already been submitted.'], 409);
        }

        // The graded questions in the language the lesson is read in.
        $localized = self::examQuestions($this->presenter->lesson($lesson, $course)['blocks']);

        return response()->json(['data' => [
            'questions' => count($localized) === count($questions) ? $localized : $questions,
            'attempt' => $this->attemptOf($user->id, $lesson->id),
        ]], 201);
    }

    /** The data for the completion certificate; refused until every exam is taken. */
    public function certificate(Request $request, string $slug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();
        $user = $request->user();
        $progress = $this->progressData($user->id, $course->id);
        abort_unless($progress['course_completed'], 403, 'Take every lesson\'s exam to complete the course.');

        $rows = collect($progress['exams']);

        return response()->json(['data' => [
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->name,
            'course' => $course->title,
            'course_ar' => $course->title_ar,
            'score' => $progress['score'],
            'exams' => $rows->count(),
            'completed_at' => $rows->max('submitted_at'),
        ]]);
    }

    /** The questions of a lesson's quiz blocks, in order. */
    public static function examQuestions(array $blocks): array
    {
        return collect($blocks)->where('type', 'quiz')->flatMap(fn ($b) => $b['questions'] ?? [])->values()->all();
    }

    /** An answer (one index or several) as a sorted list of distinct ints. */
    private static function answerSet($answer): array
    {
        $set = array_values(array_unique(array_map('intval', array_filter((array) $answer, 'is_numeric'))));
        sort($set);

        return $set;
    }

    private function attemptOf(int $userId, int $lessonId): ?array
    {
        $row = DB::table('learning_exam_attempts')->where('user_id', $userId)->where('lesson_id', $lessonId)->first();

        return $row ? [
            'answers' => json_decode($row->answers, true),
            'score' => (int) $row->score,
            'total' => (int) $row->total,
            'submitted_at' => $row->submitted_at,
        ] : null;
    }

    /**
     * A member's progress through a course. The course is complete only when
     * every published lesson that has an exam has been examined; reading alone
     * does not count.
     */
    private function progressData(int $userId, int $courseId): array
    {
        $withExam = LearningLesson::query()
            ->where('course_id', $courseId)->where('status', 'published')
            ->get(['id', 'slug', 'blocks'])
            ->filter(fn ($l) => self::examQuestions($l->blocks ?? []))
            ->pluck('slug', 'id');

        $exams = DB::table('learning_exam_attempts')
            ->where('user_id', $userId)->whereIn('lesson_id', $withExam->keys())
            ->get(['lesson_id', 'score', 'total', 'submitted_at'])
            ->mapWithKeys(fn ($r) => [$withExam[$r->lesson_id] => [
                'score' => (int) $r->score, 'total' => (int) $r->total, 'submitted_at' => $r->submitted_at,
            ]]);

        $total = $exams->sum('total');

        return [
            'completed' => $this->completedSlugs($userId, $courseId),
            'exams' => (object) $exams->all(),
            'exams_required' => $withExam->count(),
            'course_completed' => $withExam->isNotEmpty() && $exams->count() === $withExam->count(),
            'score' => $total ? (int) round($exams->sum('score') * 100 / $total) : null,
        ];
    }

    /** The slugs of the lessons the member has completed in a course. */
    public function progress(Request $request, string $slug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $this->progressData($request->user()->id, $course->id)]);
    }

    /**
     * Marks lessons complete (or not). Takes several slugs at once so the
     * progress a browser kept before it was signed in can be uploaded in one go.
     */
    public function updateProgress(Request $request, string $slug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();
        $input = $request->validate([
            'lessons' => 'required|array|max:500',
            'lessons.*' => 'string|max:190',
            'done' => 'required|boolean',
        ]);
        $userId = $request->user()->id;

        $ids = LearningLesson::query()
            ->where('course_id', $course->id)
            ->where('status', 'published')
            ->whereIn('slug', $input['lessons'])
            ->pluck('id');

        if ($input['done']) {
            DB::table('learning_lesson_progress')->insertOrIgnore(
                $ids->map(fn ($id) => ['user_id' => $userId, 'lesson_id' => $id, 'completed_at' => now()])->all()
            );
        } else {
            DB::table('learning_lesson_progress')->where('user_id', $userId)->whereIn('lesson_id', $ids)->delete();
        }

        return response()->json(['data' => $this->progressData($userId, $course->id)]);
    }

    private function completedSlugs(int $userId, int $courseId): array
    {
        return DB::table('learning_lesson_progress as p')
            ->join('learning_lessons as l', 'l.id', '=', 'p.lesson_id')
            ->where('p.user_id', $userId)
            ->where('l.course_id', $courseId)
            ->where('l.status', 'published')
            ->pluck('l.slug')
            ->all();
    }

    public function cover(string $slug)
    {
        $course = $this->publishedCourses()->where('slug', $slug)->firstOrFail();

        abort_unless($course->cover_path && Storage::disk('local')->exists($course->cover_path), 404);

        return response()->file(Storage::disk('local')->path($course->cover_path), [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * An uploaded image or video. Served by id; the extension in the url is
     * cosmetic. Range requests are honoured so long videos can be seeked.
     */
    public function media(string $file)
    {
        $id = (int) pathinfo($file, PATHINFO_FILENAME);
        $media = LearningMedia::findOrFail($id);

        abort_unless(Storage::disk('local')->exists($media->path), 404);

        return response()->file(Storage::disk('local')->path($media->path), [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    /**
     * A sitemap of every public course and written lesson, in every language it is written in,
     * with the hreflang pairs. It is built from the database, so a new batch
     * of lessons is listed as soon as the seeder runs, with no frontend
     * build. robots.txt on the main site points crawlers here; a sitemap on
     * another host is valid when robots.txt submits it.
     *
     * Review topics (a single pointer to the lesson that teaches them) are
     * left out: they are thin by design and the page itself is noindex.
     */
    public function sitemap()
    {
        $xml = cache()->remember('learn:sitemap', now()->addHour(), function () {
            // The public site, as in the frontend's SITE_ORIGIN. Not taken from
            // FRONTEND_URL, which is a localhost address in development.
            $origin = 'https://frugaldomain.site';

            $courses = $this->publishedCourses()->get(['id', 'slug', 'updated_at']);
            $lessons = LearningLesson::query()
                ->whereIn('course_id', $courses->pluck('id'))
                ->where('status', 'published')
                ->where(fn ($q) => $q->whereNull('summary')->orWhere('summary', 'not like', 'A review topic:%'))
                ->get(['id', 'course_id', 'slug', 'summary_ar', 'updated_at']);
            $slugOf = $courses->pluck('slug', 'id');

            // Extra languages (hi, zh, tr) each course and lesson is written in.
            // A course counts once its syllabus is translated, a lesson once its body is.
            $extra = LearningTranslation::query()
                ->whereIn('locale', LearningTranslation::LOCALES)
                ->where(fn ($q) => $q->where('model_type', 'course')
                    ->orWhere(fn ($q) => $q->where('model_type', 'lesson')->whereNotNull('blocks')))
                ->get(['model_type', 'model_id', 'locale'])
                ->groupBy(fn ($row) => $row->model_type.':'.$row->model_id)
                ->map(fn ($rows) => $rows->pluck('locale')->sort()->values()->all());

            $entries = [];
            foreach ($courses as $course) {
                $entries[] = ["/learn/{$course->slug}", $course->updated_at,
                    ['en', 'ar', ...($extra["course:{$course->id}"] ?? [])], '0.8'];
            }
            foreach ($lessons as $lesson) {
                $entries[] = [
                    "/learn/{$slugOf[$lesson->course_id]}/{$lesson->slug}",
                    $lesson->updated_at,
                    ['en', ...(filled($lesson->summary_ar) ? ['ar'] : []), ...($extra["lesson:{$lesson->id}"] ?? [])],
                    '0.7',
                ];
            }

            $hreflang = ['en' => 'en', 'ar' => 'ar', 'hi' => 'hi', 'zh' => 'zh-Hans', 'tr' => 'tr'];
            $urlOf = fn (string $locale, string $path) => $origin.($locale === 'en' ? '' : '/'.$locale).$path;
            $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";
            foreach ($entries as [$path, $updated, $locales, $priority]) {
                $links = '';
                if (count($locales) > 1) {
                    foreach ($locales as $locale) {
                        $links .= '<xhtml:link rel="alternate" hreflang="'.$hreflang[$locale].'" href="'.$e($urlOf($locale, $path)).'"/>';
                    }
                    $links .= '<xhtml:link rel="alternate" hreflang="x-default" href="'.$e($urlOf('en', $path)).'"/>';
                }
                $lastmod = $updated ? '<lastmod>'.$updated->toDateString().'</lastmod>' : '';
                foreach ($locales as $locale) {
                    $out .= '<url><loc>'.$e($urlOf($locale, $path)).'</loc>'.$lastmod.'<priority>'.$priority.'</priority>'.$links.'</url>'."\n";
                }
            }

            return $out.'</urlset>'."\n";
        });

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function publishedCourses()
    {
        return LearningCourse::query()
            ->where('status', 'published')
            ->whereHas('category', fn ($q) => $q->where('status', 'active'));
    }
}
