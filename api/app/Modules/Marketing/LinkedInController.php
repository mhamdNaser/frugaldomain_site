<?php

namespace App\Modules\Marketing;

use App\Modules\User\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

class LinkedInController
{
    public function __construct(private LinkedIn $linkedin) {}

    private function rows()
    {
        return DB::table('linkedin_connections')->where('provider', 'linkedin');
    }

    private function status(): array
    {
        $row = $this->rows()->first();
        if (! $row) {
            return ['status' => 'disconnected'];
        }

        return [
            'status' => $row->expires_at <= time() ? 'expired' : $row->status,
            'organization_id' => $row->organization_id, 'organization_name' => $row->organization_name,
            'expires_at' => $row->expires_at, 'verified_at' => $row->verified_at,
        ];
    }

    public function settings()
    {
        return view('linkedin', [
            'login' => false, 'callback' => $this->linkedin->callback(), 'connection' => $this->status(),
            'issue' => $this->linkedin->ready(), 'scopes' => implode(' ', LinkedIn::SCOPES),
            'authorization' => LinkedIn::AUTH,
        ]);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:512']);
        $user = User::where('email', $data['email'])->first();
        abort_unless($user && Hash::check($data['password'], $user->password) && $user->hasAnyRole(['admin', 'super-admin']), 403);
        $request->session()->regenerate();
        session(['linkedin_admin' => $user->id, 'linkedin_until' => time() + 900]);

        return redirect()->route('linkedin.settings');
    }

    public function connect(Request $request)
    {
        abort_unless($request->headers->get('Sec-Fetch-Site') === 'same-origin', 403);
        if ($issue = $this->linkedin->ready()) {
            return response()->json(['error' => $issue], 503);
        }
        $state = bin2hex(random_bytes(32));
        session(['linkedin_flow' => [hash('sha256', $state), time() + 600, $request->attributes->get('admin_id'), $this->linkedin->callback()]]);

        return redirect()->away($this->linkedin->authorize($state));
    }

    public function callback(Request $request)
    {
        $flow = session('linkedin_flow');
        $state = $request->query('state');
        if (! $flow || ! is_string($state) || ! hash_equals($flow[0], hash('sha256', $state))
            || $flow[1] <= time() || $flow[2] !== $request->attributes->get('admin_id')
            || $flow[3] !== $this->linkedin->callback() || ! Cache::add('linkedin.used.'.$flow[0], 1, 610)) {
            return response()->json(['error' => 'invalid_state'], 400);
        }
        session()->forget('linkedin_flow');
        if ($request->has('error')) {
            return response()->json(['error' => in_array($request->query('error'), ['invalid_scope', 'unauthorized_scope_error'], true)
                ? 'community_management_approval_required' : 'authorization_denied'], 400);
        }
        $code = $request->query('code');
        if (! is_string($code) || ! $code || $this->linkedin->ready()) {
            return response()->json(['error' => 'invalid_callback'], 400);
        }
        try {
            $token = $this->linkedin->exchange($code);
            $data = $this->linkedin->inspect($token);
            DB::table('linkedin_connections')->updateOrInsert(['provider' => 'linkedin'],
                $data + ['token' => Crypt::encryptString($token), 'connected_at' => now()]);

            return redirect()->route('linkedin.settings');
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    private function failure(Throwable $e)
    {
        return response()->json(['error' => get_class($e) === DomainException::class ? $e->getMessage() : 'integration_failed'], 422);
    }

    public function action(Request $request)
    {
        $action = $request->route('action');
        if ($action === 'disconnect') {
            $this->rows()->delete();

            return response()->json($this->status());
        }
        if (in_array($action, ['status', 'organization'], true)) {
            return response()->json($this->status());
        }
        $row = $this->rows()->first();
        if (! $row || $this->linkedin->ready() || $row->organization_id !== config('linkedin.organization')) {
            return response()->json(['error' => 'connection_required'], 409);
        }
        if ($action === 'publish') {
            $request->validate(['text' => 'required|string|max:3000', 'request_id' => 'required|uuid']);
        }
        $current = $this->rows()->where('token', $row->token);
        try {
            $token = Crypt::decryptString($row->token);
            $data = $this->linkedin->inspect($token);
            if ($data['member'] !== $row->member) {
                throw new DomainException('member_mismatch');
            }
            $current->update($data);
        } catch (Throwable $e) {
            $current->update(['status' => 'verification_failed']);

            return $this->failure($e);
        }
        if ($action === 'publish') {
            if (! $current->exists() || ! Cache::add('linkedin.post.'.$request->input('request_id'), 1, 86400)) {
                return response()->json(['error' => 'duplicate_or_disconnected'], 409);
            }
            try {
                $this->linkedin->publish($token, $request->input('text'));

                return response()->json(['status' => 'published'], 201);
            } catch (Throwable $e) {
                return $this->failure($e);
            }
        }

        return response()->json($this->status());
    }
}
