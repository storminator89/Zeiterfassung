<?php

namespace App\Http\Admin;

use App\Auth\LegacyUser;
use Illuminate\Http\Request;

final readonly class HolidaySession
{
    public static function draft(Request $request, LegacyUser $actor): ?array
    {
        $draft=$request->session()->get('chrono_holiday_automatic');
        if (!is_array($draft) || ($draft['actor'] ?? null)!==(int)$actor->getKey()
            || ($draft['generation'] ?? null)!==$actor->auth_generation
            || !is_int($draft['loaded_at'] ?? null) || $draft['loaded_at']>time() || time()-$draft['loaded_at']>600
            || !is_string($draft['token'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D',$draft['token'])
            || !is_string($draft['year'] ?? null) || !is_string($draft['json'] ?? null) || !is_array($draft['preview'] ?? null)) {
            return null;
        }
        return $draft;
    }

    public static function receipt(Request $request, LegacyUser $actor): ?array
    {
        $holidayRefillReceipt = null;
        $holidayReceipt = $request->session()->pull('chrono_holiday_refill_receipt');
        if ($actor->auth_source === 'local' && is_array($holidayReceipt) && ($holidayReceipt['actor'] ?? null) === (int) $actor->getAuthIdentifier()
            && is_array($holidayReceipt['result'] ?? null)) {
            $value = $holidayReceipt['result'];
            if (is_int($value['year'] ?? null) && $value['year'] >= 1 && $value['year'] <= 9999
                && ($value['region'] ?? null) === 'BW') {
                $valid = true;
                foreach (['inserted', 'unchanged', 'conditional_omitted'] as $field) {
                    $valid = $valid && is_int($value[$field] ?? null) && $value[$field] >= 0 && $value[$field] <= 366;
                }
                if ($valid) { $holidayRefillReceipt = array_intersect_key($value, array_flip(['year', 'inserted', 'unchanged', 'conditional_omitted'])); }
            }
        }
        return $holidayRefillReceipt;
    }
}
