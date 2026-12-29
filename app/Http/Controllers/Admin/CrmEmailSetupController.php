<?php

namespace App\Http\Controllers\Admin;

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ghl\GhlConnection;
use App\Services\Ghl\UnifiedCrmConnection;
use App\Services\UnifiedCrmGmail;
use App\Support\CaseRecordAccess;
use App\Support\UnifiedCrmAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

final class CrmEmailSetupController
{
    public function __invoke(Request $request, UnifiedCrmConnection $connection, UnifiedCrmGmail $gmail): JsonResponse
    {
        abort_unless(UnifiedCrmAccess::enabled() && CaseRecordAccess::canManage($request) && $request->user()->isSuperAdmin(), 403);
        abort_if($connection->personalOnly(), 422, 'Staff email has already been initialized.');
        abort_unless(function_exists('sodium_crypto_box_seal_open'), 503);
        $input = $request->validate(['action' => 'required|in:prepare,apply', 'sealed' => 'required_if:action,apply|string|max:24000']);
        $key = 'crm-import:'.hash('sha256', $request->session()->token().':'.$request->user()->id);
        if ($input['action'] === 'prepare') {
            $pair = sodium_crypto_box_keypair();
            Cache::put($key, Crypt::encryptString(base64_encode($pair)), 600);

            return response()->json(['publicKey' => base64_encode(sodium_crypto_box_publickey($pair))])->header('Cache-Control', 'no-store');
        }

        $stored = Cache::lock($key.':lock', 5)->get(fn () => Cache::pull($key));
        abort_unless($stored, 422, 'Prepare a fresh import key.');
        try {
            $clear = sodium_crypto_box_seal_open(base64_decode($input['sealed'], true), base64_decode(Crypt::decryptString($stored)));
            $data = json_decode($clear ?: '', true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            abort(422, 'Invalid encrypted configuration.');
        }
        $secret = ['required', 'string', 'min:20', 'max:4096', 'regex:/^\S+$/'];
        abort_unless(is_array($data) && ($data['location'] ?? '') === GhlConnection::LOCATION && Validator::make($data, [
            'messages_token' => $secret, 'staff_token' => $secret, 'company_id' => 'required|alpha_num|max:80',
            'client_id' => 'required|string|max:255|ends_with:.apps.googleusercontent.com', 'client_secret' => $secret,
        ])->passes(), 422, 'Check the location and credentials.');
        abort_if(config('services.crm_gmail.client_id') || ($gmail->clientId() && $gmail->clientId() !== $data['client_id']),
            409, 'Another Google client is already configured.');

        $failure = 'Could not save the configuration.';
        try {
            $count = DB::transaction(function () use ($connection, $request, $data, &$failure) {
                foreach (['messages_token', 'staff_token'] as $name) {
                    Setting::set('unified_crm_ghl.'.$name, Crypt::encryptString($data[$name]));
                }
                Setting::set('unified_crm_ghl.company_id', $data['company_id']);
                foreach (['messages', 'staff'] as $kind) {
                    $failure = "HighLevel $kind check failed. No changes saved.";
                    if ($connection->verify($kind) !== 200) {
                        throw new RuntimeException();
                    }
                }
                $failure = 'Could not save staff senders. No changes saved.';
                foreach (['client_id', 'client_secret'] as $name) {
                    Setting::set('unified_crm_gmail.'.$name, Crypt::encryptString($data[$name]));
                }
                Setting::set('unified_crm_ghl.sender', 'hello@mail.luvep.com');
                Setting::set('unified_crm_ghl.personal_only', true, 'bool');
                $count = 0;
                $users = User::where('is_active', true)->whereIn('role', config('hr.internal_roles'))
                    ->orderByRaw('case when id = ? then 0 else 1 end', [$request->user()->id])->orderBy('id')->lockForUpdate()->get();
                foreach ($users as $user) {
                    if (UnifiedCrmAccess::staff($user)) {
                        $connection->assignStaffSender($user);
                        if (! $connection->sender($user)) {
                            throw new RuntimeException();
                        }
                        $count++;
                    }
                }
                ActivityLog::record('crm_email.configured', ['properties' => ['staff_senders' => $count]]);

                return $count;
            });
        } catch (Throwable) {
            abort(422, $failure);
        }

        return response()->json(['senders' => $count])->header('Cache-Control', 'no-store');
    }
}
