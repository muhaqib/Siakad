<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ZoomService
{
    public function api(): PendingRequest
    {
        if (! config('zoom.client_id') || ! config('zoom.host_id') || ! config('zoom.client_secret') || ! config('zoom.account_id')) {
            throw new RuntimeException('Integrasi Zoom belum dikonfigurasi.');
        }
        $token = Cache::remember('zoom.oauth.token', 3300, fn () => Http::timeout(20)->withBasicAuth(config('zoom.client_id'), config('zoom.client_secret'))->asForm()->post('https://zoom.us/oauth/token', ['grant_type' => 'account_credentials', 'account_id' => config('zoom.account_id')])->throw()->json('access_token'));

        return Http::baseUrl('https://api.zoom.us/v2')->withToken($token)->timeout(25);
    }

    public function participants(string $uuid): array
    {
        $rows = [];
        $token = '';
        $seen = [];
        do {
            if (isset($seen[$token])) {
                throw new RuntimeException('Pagination Zoom tidak lengkap.');
            }
            $seen[$token] = true;
            $data = $this->api()->get('/past_meetings/'.(str_contains($uuid, '/') ? rawurlencode(rawurlencode($uuid)) : rawurlencode($uuid)).'/participants', ['page_size' => 300, 'next_page_token' => $token, 'include_fields' => 'registrant_id'])->throw()->json();
            if (! array_key_exists('participants', $data)) {
                throw new RuntimeException('Data Zoom belum lengkap.');
            }
            $rows = array_merge($rows, $data['participants']);
            $token = $data['next_page_token'] ?? '';
        } while ($token !== '');

        if (isset($data['total_records']) && count($rows) !== (int) $data['total_records']) {
            throw new RuntimeException('Data Zoom belum lengkap.');
        }
        foreach ($rows as &$row) {
            if (isset($row['duration']) && (int) $row['duration'] === 0 && ($row['status'] ?? '') !== 'in_waiting_room') {
                throw new RuntimeException('Durasi Zoom belum selesai diproses.');
            }
            $row['_instance_uuid'] = $uuid;
            $row['_identity_key'] = empty($row['user_id']) ? null : hash('sha256', $uuid.':'.$row['user_id'].':'.($row['join_time'] ?? ''));
        }
        unset($row);

        return $rows;
    }

    public function register(string $meetingId, string $email, string $name, string $nim): array
    {
        $matches = [];
        $page = 1;
        do {
            $data = $this->api()->get('/meetings/'.$meetingId.'/registrants', ['status' => 'approved', 'page_size' => 300, 'page_number' => $page])->throw()->json();
            if (! isset($data['registrants'])) {
                throw new RuntimeException('Daftar registrasi Zoom belum tersedia.');
            }
            foreach ($data['registrants'] as $registrant) {
                if (strtolower($registrant['email'] ?? '') === strtolower($email)) {
                    $matches[] = $registrant;
                }
            }
            $page++;
        } while ($page <= ($data['page_count'] ?? 1));
        if (count($matches) > 1) {
            throw new RuntimeException('Registrasi peserta ambigu.');
        }
        if ($matches) {
            $data = $this->api()->get('/meetings/'.$meetingId.'/registrants/'.rawurlencode($matches[0]['id']))->throw()->json();

            return ['registrant_id' => $data['id'] ?? $matches[0]['id'], 'join_url' => $data['join_url'] ?? null];
        }

        return $this->api()->post('/meetings/'.$meetingId.'/registrants', ['email' => $email, 'first_name' => $name, 'last_name' => $nim])->throw()->json();
    }
}
