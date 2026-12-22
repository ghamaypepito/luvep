<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class GhlConnectorController extends Controller
{
    public function index(Request $request, GhlConnection $ghl)
    {
        $data = ['connection' => $ghl->state(), 'unifiedCrm' => \App\Support\UnifiedCrmAccess::enabled()
            ? $this->unifiedCrmState(app(UnifiedCrmConnection::class)) : null];

        return $request->wantsJson() ? response()->json($data) : inertia('admin/GhlConnectors', $data);
    }

    private function unifiedCrmState(UnifiedCrmConnection $connection): array
    {
        return [
            'personalOnly' => $connection->personalOnly(),
            'gmailConfigured' => app(\App\Services\UnifiedCrmGmail::class)->configured(),
            'messagesConfigured' => $connection->token() !== '',
            'staffConfigured' => $connection->staffToken() !== '',
            'companyId' => $connection->companyId(),
            'sender' => $connection->sender(),
            'recipient' => $connection->recipient(),
        ];
    }

    public function saveUnifiedCrm(Request $request, UnifiedCrmConnection $connection)
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled() && $request->user()?->isSuperAdmin(), 404);
        $values = $request->validate([
            'messages_token' => ['nullable', 'string', 'min:20', 'max:4096', 'regex:/^\S+$/'],
            'staff_token' => ['nullable', 'string', 'min:20', 'max:4096', 'regex:/^\S+$/'],
            'company_id' => 'nullable|alpha_num|max:80',
            'sender' => 'nullable|email:rfc|max:255',
            'recipient' => 'nullable|email:rfc|max:255',
        ]);
        if ($connection->personalOnly()) {
            unset($values['sender']);
        }
        DB::transaction(function () use ($values) {
            foreach ($values as $key => $value) {
                if (in_array($key, ['messages_token', 'staff_token'], true)) {
                    if ($value) {
                        Setting::set('unified_crm_ghl.'.$key, Crypt::encryptString($value));
                    }
                } else {
                    Setting::set('unified_crm_ghl.'.$key, $value ?? '');
                }
            }
        });

        return response()->json($this->unifiedCrmState($connection))->header('Cache-Control', 'no-store');
    }

    public function verifyUnifiedCrm(Request $request, UnifiedCrmConnection $connection)
    {
        abort_unless(\App\Support\UnifiedCrmAccess::enabled() && $request->user()?->isSuperAdmin(), 404);
        $input = $request->validate(['kind' => 'required|in:messages,staff']);
        try {
            $status = $connection->verify($input['kind']);
        } catch (\Illuminate\Http\Client\ConnectionException $exception) {
            $status = 503;
        }

        return response()->json(['upstreamStatus' => $status], $status === 200 ? 200 : 422);
    }

    public function update(Request $request, GhlConnection $ghl)
    {
        $data = $request->validate(['ghl_api_token' => ['nullable', 'string', 'min:20', 'max:4096', 'regex:/^\S+$/'],
            'remove_saved_token' => 'sometimes|boolean', 'location_id' => 'prohibited']);
        DB::transaction(function () use ($data, $ghl) {
            $changed = false;
            if ($data['remove_saved_token'] ?? false) {
                Setting::set('ghl_connector.token', '');
                $changed = true;
            } elseif (! empty($data['ghl_api_token'])) {
                Setting::set('ghl_connector.token', Crypt::encryptString($data['ghl_api_token']), 'string', 'Encrypted EP GHL credential', 'ghl_connector');
                $changed = true;
            }
            if ($changed) {
                $ghl->clearVerification();
            }
            ActivityLog::record('ghl_connector.updated', ['description' => 'Updated epathways GHL connection settings.', 'properties' => ['credential_changed' => $changed, 'location_id' => GhlConnection::LOCATION]]);
        });

        return response()->json(['connection' => $ghl->state(), 'message' => 'GHL credential saved. Test the EP connection next.']);
    }

    public function test(GhlConnection $ghl)
    {
        $result = $ghl->verify();
        ActivityLog::record('ghl_connector.tested', ['properties' => ['successful' => $result['ok'], 'location_id' => GhlConnection::LOCATION, 'result' => $result['code']]]);
        $message = match ($result['code']) {
            'verified' => 'EP GHL account access verified. Publishing and automatic calendar/insights sync are not enabled yet.',
            'not_configured' => 'Add an EP-authorized GHL credential, save, then test.',
            'authorization' => 'GHL denied access. Check the epathways location and Social Planner account-read permission. An OAuth installation may be required if that scope is unavailable for a private integration.',
            'location_mismatch' => 'The returned accounts do not match the epathways location. The connection was not verified.',
            default => 'Could not verify EP GHL access. Check the credential and connection, then try again.',
        };

        return response()->json(['connection' => $ghl->state(), 'accounts' => $result['accounts'], 'message' => $message], $result['ok'] ? 200 : ($result['code'] === 'not_configured' ? 422 : 502));
    }
}
