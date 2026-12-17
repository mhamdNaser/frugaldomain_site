<?php

namespace App\Modules\Marketing;

use DomainException;
use Illuminate\Support\Facades\Http;

class LinkedIn
{
    const SCOPES = ['r_organization_admin', 'w_organization_social'];

    const AUTH = 'https://www.linkedin.com/oauth/v2/authorization';

    public function callback(): string
    {
        return rtrim(config('app.url'), '/').route('linkedin.callback', [], false);
    }

    private function scopes(string $value): array
    {
        return preg_split('/[,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
    }

    public function ready(): ?string
    {
        if (array_diff(self::SCOPES, $this->scopes(config('linkedin.approved')))) {
            return 'community_management_approval_required';
        }
        if (! config('linkedin.client') || ! config('linkedin.secret') ||
            ! preg_match('/^[1-9]\d*$/D', config('linkedin.organization')) ||
            ! preg_match('/^20\d{2}(0[1-9]|1[0-2])$/D', (string) config('linkedin.version'))) {
            return 'configuration_required';
        }

        return null;
    }

    public function authorize(string $state): string
    {
        return self::AUTH.'?'.http_build_query([
            'response_type' => 'code', 'state' => $state, 'client_id' => config('linkedin.client'),
            'redirect_uri' => $this->callback(), 'scope' => implode(' ', self::SCOPES),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function oauth(string $endpoint, array $data): array
    {
        $response = Http::timeout(12)->withoutRedirecting()->asForm()->post(
            'https://www.linkedin.com/oauth/v2/'.$endpoint, $data + [
                'client_id' => config('linkedin.client'), 'client_secret' => config('linkedin.secret'),
            ]);
        if (! $response->ok() || ! is_array($response->json())) {
            throw new DomainException($response->json('error') === 'invalid_grant' ? 'code_invalid_or_expired' : 'oauth_failed');
        }

        return $response->json();
    }

    public function exchange(string $code): string
    {
        $token = $this->oauth('accessToken', [
            'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => $this->callback(),
        ])['access_token'] ?? null;
        if (! is_string($token) || ! $token) {
            throw new DomainException('oauth_failed');
        }

        return $token;
    }

    private function api(string $token)
    {
        return Http::timeout(12)->withoutRedirecting()->withToken($token)->withHeaders([
            'LinkedIn-Version' => config('linkedin.version'), 'X-Restli-Protocol-Version' => '2.0.0',
        ])->baseUrl('https://api.linkedin.com/rest/');
    }

    private function get(string $token, string $path, array $query = []): array
    {
        $response = $this->api($token)->get($path, $query);
        if (! $response->ok()) {
            throw new DomainException($response->forbidden() ? 'check_community_management_access' : 'lookup_failed');
        }

        return $response->json();
    }

    public function inspect(string $token): array
    {
        $info = $this->oauth('introspectToken', ['token' => $token]);
        if (($info['active'] ?? false) !== true || ($info['client_id'] ?? null) !== config('linkedin.client')
            || (int) ($info['expires_at'] ?? 0) <= time()) {
            throw new DomainException('inactive_token');
        }
        $scopes = $this->scopes($info['scope'] ?? '');
        if (array_diff(self::SCOPES, $scopes)) {
            throw new DomainException('missing_scopes');
        }
        $id = config('linkedin.organization');
        for ($start = 0; $start < 1000;) {
            $page = $this->get($token, 'organizationAcls', [
                'q' => 'roleAssignee', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED', 'start' => $start, 'count' => 50,
            ]);
            foreach ($page['elements'] as $acl) {
                if ($acl['organization'] !== 'urn:li:organization:'.$id || $acl['state'] !== 'APPROVED'
                    || $acl['role'] !== 'ADMINISTRATOR' || ! preg_match('/^urn:li:person:[\w-]+$/D', $acl['roleAssignee'] ?? '')) {
                    continue;
                }
                $org = $this->get($token, 'organizations/'.$id);
                if ((string) $org['id'] !== $id || $org['localizedName'] !== config('linkedin.name')) {
                    throw new DomainException('organization_mismatch');
                }

                return [
                    'organization_id' => $id, 'organization_name' => $org['localizedName'],
                    'member' => $acl['roleAssignee'], 'expires_at' => (int) $info['expires_at'],
                    'scopes' => implode(' ', $scopes), 'status' => 'connected', 'verified_at' => now(),
                ];
            }
            if (! $page['elements'] || ! collect($page['paging']['links'] ?? [])->contains('rel', 'next')) {
                break;
            }
            $start += count($page['elements']);
        }
        throw new DomainException('approved_admin_required');
    }

    public function publish(string $token, string $content): void
    {
        $response = $this->api($token)->post('posts', [
            'author' => 'urn:li:organization:'.config('linkedin.organization'),
            'commentary' => $content, 'visibility' => 'PUBLIC', 'lifecycleState' => 'PUBLISHED',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
        ]);
        if (! $response->created()) {
            throw new DomainException('publish_failed');
        }
    }
}
