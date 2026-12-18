<?php

namespace App\Listeners;

use App\Settings\CommissionSettings;
use App\Settings\SiteInfoSettings;
use App\Settings\ThemeSettings;
use Illuminate\Support\Str;
use Spatie\LaravelSettings\Events\SavingSettings;

/**
 * HBA-U11-02: every Settings save writes one 'settings' audit row with the
 * fields that changed, old and new. Encrypted fields are secrets: the row
 * says only that they changed. Hooked on the save itself, so no screen can
 * forget it; the causer is the signed-in admin, or none (System) for
 * tinker and other console writes.
 */
class LogSettingsChange
{
    /** These screens already write their own audit row (log 'theme', 'site-info', 'commission'). */
    private const OWN_AUDIT = [ThemeSettings::class, SiteInfoSettings::class, CommissionSettings::class];

    public function handle(SavingSettings $event): void
    {
        $settings = $event->settings;

        if (in_array($settings::class, self::OWN_AUDIT, true)) {
            return;
        }

        $old = $new = [];

        foreach ($event->properties as $key => $value) {
            $before = $event->originalValues?->get($key);

            if (self::same($before, $value)) {
                continue;
            }

            $secret = in_array($key, $settings::encrypted(), true);
            $old[$key] = $secret ? 'hidden' : $before;
            $new[$key] = $secret ? 'changed' : $value;
        }

        if ($new !== []) {
            activity('settings')
                ->event('updated')
                ->withChanges(['old' => $old, 'attributes' => $new])
                ->log(Str::headline(class_basename($settings)).' updated');
        }
    }

    /** "1" vs true, "5" vs 5 and null vs "" are the same stored value, not a change. */
    private static function same(mixed $before, mixed $after): bool
    {
        if (is_scalar($before) && is_scalar($after)) {
            settype($before, get_debug_type($after));
        }

        return ($before ?? '') === ($after ?? '');
    }
}
