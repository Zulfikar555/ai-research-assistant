<?php

namespace App\Http\Controllers;

use App\Models\MendeleyConnection;
use App\Services\Mendeley\HttpMendeleyClient;
use App\Services\Mendeley\MendeleyOAuthClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * In-app Mendeley OAuth (Fase 10, public use): each user connects
 * their OWN Mendeley account inside the app. The app's own Mendeley
 * app credential (MENDELEY_CLIENT_ID/SECRET) comes from env; the
 * redirect URI is APP_URL + /mendeley/callback and must be registered
 * on that Mendeley app.
 *
 * The OAuth state is validated against the session (SPEC security:
 * OAuth state validation). Tokens are stored encrypted per user
 * (Laravel 'encrypted' cast on mendeley_connections) and refreshed
 * automatically by HttpMendeleyClient. The user's Mendeley password
 * is never asked for or seen here.
 */
class MendeleyOAuthController extends Controller
{
    public function __construct(
        private readonly MendeleyOAuthClient $oauth,
    ) {}

    /** Send the user to Mendeley to authorize this app. */
    public function connect(Request $request): RedirectResponse
    {
        if (! $this->oauth->isConfigured()) {
            return redirect()->route('dashboard')
                ->with('error', 'Mendeley belum dikonfigurasi di deployment ini (MENDELEY_CLIENT_ID/SECRET belum diatur).');
        }

        $state = bin2hex(random_bytes(32));
        $request->session()->put('mendeley_oauth_state', $state);

        return redirect()->away($this->oauth->authorizeUrl($state));
    }

    /**
     * Mendeley redirects back here with ?code=&state=. Exchange the
     * code for tokens, store them encrypted on the user's connection
     * row, and fetch the profile to confirm the connection works.
     */
    public function callback(Request $request): RedirectResponse
    {
        $expectedState = (string) $request->session()->pull('mendeley_oauth_state', '');
        $state = (string) $request->query('state', '');

        if ($expectedState === '' || ! hash_equals($expectedState, $state)) {
            Log::warning('mendeley.oauth.bad_state', ['user_id' => $request->user()->id]);

            return redirect()->route('dashboard')
                ->with('error', 'Verifikasi Mendeley gagal (state tidak cocok). Coba hubungkan lagi.');
        }

        if ($request->query('error') !== null) {
            return redirect()->route('dashboard')
                ->with('error', 'Mendeley tidak memberikan izin ('.mb_substr((string) $request->query('error'), 0, 100).'). Coba lagi bila kamu berubah pikiran.');
        }

        $code = (string) $request->query('code', '');

        if ($code === '') {
            return redirect()->route('dashboard')
                ->with('error', 'Mendeley tidak mengembalikan kode otorisasi. Coba hubungkan lagi.');
        }

        $tokens = $this->oauth->exchangeCode($code);

        if ($tokens === null) {
            return redirect()->route('dashboard')
                ->with('error', 'Gagal menukar kode otorisasi Mendeley. Coba hubungkan lagi.');
        }

        $user = $request->user();

        $connection = MendeleyConnection::updateOrCreate(
            ['user_id' => $user->id],
            [
                'source' => 'oauth',
                'status' => 'connected',
                'access_token' => $tokens['access_token'],
                'refresh_token' => $tokens['refresh_token'],
                'token_expires_at' => $tokens['expires_in'] !== null
                    ? now()->addSeconds($tokens['expires_in'])
                    : null,
                'connected_at' => now(),
                'last_error' => null,
            ]
        );

        // Confirm the tokens work and fill in the profile (name/email)
        // plus the library size, so the dashboard shows real data.
        $client = new HttpMendeleyClient($connection->fresh(), $this->oauth, (int) config('mendeley.timeout', 30));
        $profile = $client->profile();

        if ($profile->ok && is_array($profile->data)) {
            $data = $profile->data;
            $name = (string) ($data['display_name'] ?? '');
            if ($name === '') {
                $name = trim(
                    trim((string) ($data['first_name'] ?? '')).' '.trim((string) ($data['last_name'] ?? ''))
                );
            }

            $connection->update([
                'profile_name' => $name !== '' ? $name : null,
                'profile_email' => isset($data['email']) && is_string($data['email']) ? $data['email'] : null,
                'mendeley_user_id' => isset($data['id']) ? (string) $data['id'] : null,
            ]);

            $listed = $client->listDocuments((int) config('mendeley.import_limit', 100));
            if ($listed->ok && is_array($listed->data)) {
                $connection->update(['library_count' => count($listed->data)]);
            }
        }

        Log::info('mendeley.oauth.connected', ['user_id' => $user->id]);

        return redirect()->route('dashboard')
            ->with('success', 'Mendeley terhubung. Paper yang kamu simpan akan otomatis tersinkron ke library Mendeley kamu.');
    }
}
