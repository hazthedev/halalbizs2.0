<?php

use App\Enums\CommissionBasis;
use App\Listeners\LogSettingsChange;
use App\Livewire\Admin\Finance\Commission;
use App\Livewire\Admin\System\AuditLog;
use App\Livewire\Admin\System\Settings;
use App\Livewire\Admin\System\Staff;
use App\Models\Store;
use App\Models\User;
use App\Settings\CodSettings;
use App\Settings\CommissionSettings;
use App\Settings\Ipay88Settings;
use App\Settings\ModerationSettings;
use App\Settings\OrderSettings;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\LaravelSettings\Events\SavingSettings;
use Spatie\LaravelSettings\Events\SettingsSaved;

function systemAdmin(): User
{
    test()->seed(RoleSeeder::class);

    $user = User::factory()->create(['two_factor_method' => 'email']); // admins need 2FA (EnsureAdmin)
    makeAdmin($user);

    return $user;
}

// ── Settings ────────────────────────────────────────────────────────────

test('order settings persist including the RM payout minimum as sen', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->set('returnWindowDays', '10')
        ->set('autoCompleteDays', '14')
        ->set('unpaidExpiryMinutes', '90')
        ->set('payoutMin', '100.00')
        ->call('saveOrder')
        ->assertHasNoErrors();

    $settings = app(OrderSettings::class)->refresh();

    expect($settings->return_window_days)->toBe(10)
        ->and($settings->auto_complete_days)->toBe(14)
        ->and($settings->unpaid_expiry_minutes)->toBe(90)
        ->and($settings->payout_min_sen)->toBe(10000);
});

test('cod settings persist with RM-to-sen conversion', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->set('codEnabled', false)
        ->set('codMaxOrder', '750.00')
        ->call('saveCod')
        ->assertHasNoErrors();

    $settings = app(CodSettings::class)->refresh();

    expect($settings->enabled)->toBeFalse()
        ->and($settings->max_order_sen)->toBe(75000);
});

test('moderation settings persist', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->set('requireProductApproval', true)
        ->call('saveModeration')
        ->assertHasNoErrors();

    expect(app(ModerationSettings::class)->refresh()->require_product_approval)->toBeTrue();
});

test('G247: a superadmin turns WHIP auto-approve on from the moderation card', function () {
    $admin = systemAdmin();
    $admin->forceFill(['is_superadmin' => true])->save();

    Livewire::actingAs($admin->fresh())->test(Settings::class)
        ->assertSee('Approve WHIP-confirmed certificates without admin review')
        ->set('whipAutoApprove', true)
        ->call('saveModeration')
        ->assertHasNoErrors();

    expect(app(ModerationSettings::class)->refresh()->whip_auto_approve)->toBeTrue();
});

test('G247: an admin who is not a superadmin cannot change WHIP auto-approve', function () {
    Livewire::actingAs(systemAdmin())->test(Settings::class)
        ->assertDontSee('Approve WHIP-confirmed certificates without admin review')
        ->set('whipAutoApprove', true)
        ->set('requireProductApproval', true)
        ->call('saveModeration');

    $settings = app(ModerationSettings::class)->refresh();
    expect($settings->whip_auto_approve)->toBeFalse()
        ->and($settings->require_product_approval)->toBeTrue();
});

test('an invalid RM amount blocks the order settings save', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->set('payoutMin', 'not-money')
        ->call('saveOrder')
        ->assertHasErrors(['payoutMin']);
});

test('iPay88 readiness is fail-closed until both credentials are saved', function () {
    $component = Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->assertSee('Not configured')
        ->assertSee('Online payment is hidden from buyers until both credentials are saved.')
        ->set('merchantCode', 'M00001')
        ->call('saveIpay88')
        ->assertSee('Not configured');

    expect(app(Ipay88Settings::class)->refresh()->merchant_code)->toBe('M00001');

    $component
        ->set('merchantKey', 'TestKey123')
        ->call('saveIpay88')
        ->assertSee('Sandbox configured')
        ->assertSee('Credentials are complete. Run the connection test before sandbox checkout testing.');
});

// ── Settings audit (HBA-U11-02) ─────────────────────────────────────────

test('HBA-U11-02: each settings save writes one audit row naming the admin, with old and new of only the changed fields', function () {
    test()->seed(CurrencySeeder::class); // saveGeneral validates display currencies against this table
    $admin = systemAdmin();

    Livewire::actingAs($admin)->test(Settings::class)
        ->set('merchantCode', 'M99999')
        ->set('merchantKey', 'hbt17-ipay-key-value')
        ->set('sandbox', false)
        ->call('saveIpay88')->assertHasNoErrors()
        ->set('codMaxOrder', '99999.00')
        ->call('saveCod')->assertHasNoErrors()
        ->set('purchasingEnabled', false)
        ->call('saveGeneral')->assertHasNoErrors();

    expect(app(Ipay88Settings::class)->refresh()->merchant_code)->toBe('M99999'); // the saves landed

    $rows = Activity::where('log_name', 'settings')->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('causer_id')->unique()->all())->toBe([$admin->id])
        ->and($rows->map(fn (Activity $a) => $a->attribute_changes->all())->all())->toBe([
            ['old' => ['merchant_code' => '', 'merchant_key' => 'hidden', 'sandbox' => true], 'attributes' => ['merchant_code' => 'M99999', 'merchant_key' => 'changed', 'sandbox' => false]],
            ['old' => ['max_order_sen' => 50000], 'attributes' => ['max_order_sen' => 9999900]],
            ['old' => ['purchasing_enabled' => true], 'attributes' => ['purchasing_enabled' => false]],
        ])
        ->and(DB::table('activity_log')->get()->toJson())->not->toContain('hbt17-ipay-key-value');
});

test('HBA-U11-02: a settings save that changes nothing writes no audit row, blank secrets included', function () {
    test()->seed(CurrencySeeder::class);
    app(Ipay88Settings::class)->fill(['merchant_key' => 'hbt17-stored-key'])->save(); // a key is set; the form shows it blank
    Activity::query()->delete();

    $component = Livewire::actingAs(systemAdmin())->test(Settings::class);
    foreach (['saveGeneral', 'saveOrder', 'saveCod', 'saveMobileApp', 'saveModeration', 'saveSecurity', 'saveTracking', 'saveIpay88'] as $save) {
        $component->call($save)->assertHasNoErrors();
    }

    expect(Activity::where('log_name', 'settings')->count())->toBe(0);
});

test('HBA-U11-02: a save where only a secret changed records it as changed, never the value', function () {
    $admin = systemAdmin();

    Livewire::actingAs($admin)->test(Settings::class)
        ->set('turnstileSecret', 'hbt17-turnstile-secret')
        ->call('saveSecurity')->assertHasNoErrors();

    expect(Activity::where('log_name', 'settings')->sole()->attribute_changes->all())
        ->toBe(['old' => ['turnstile_secret' => 'hidden'], 'attributes' => ['turnstile_secret' => 'changed']])
        ->and(DB::table('activity_log')->get()->toJson())->not->toContain('hbt17-turnstile-secret');
});

test('HBA-U11-02: a settings write outside the admin screen is logged with no causer', function () {
    app(CodSettings::class)->fill(['enabled' => false])->save();

    $row = Activity::where('log_name', 'settings')->sole();
    expect($row->causer_id)->toBeNull()
        ->and($row->attribute_changes['attributes'])->toBe(['enabled' => false]);

    Livewire::actingAs(systemAdmin())->test(AuditLog::class)
        ->set('subjectType', 'Settings')
        ->assertSee('Cod Settings updated')
        ->assertSee('System');
});

test('HBA-U11-02: every encrypted settings field, set and then cleared, is logged only as changed and its value is nowhere in activity_log', function () {
    $fields = collect(glob(app_path('Settings/*.php')))
        ->map(fn (string $file) => 'App\\Settings\\'.basename($file, '.php'))
        ->flatMap(fn (string $class) => array_map(fn (string $key) => [$class, $key], $class::encrypted()));

    expect($fields->map(fn ($f) => class_basename($f[0]).'.'.$f[1])->all())->toEqualCanonicalizing([
        'Ipay88Settings.merchant_key', 'SecuritySettings.turnstile_secret', 'SecuritySettings.google_client_secret', 'SecuritySettings.sms_provider_key',
    ]);

    foreach ($fields as [$class, $key]) {
        app($class)->fill([$key => "hbt17-marker-{$key}"])->save();
        app($class)->fill([$key => ''])->save(); // a deliberate clear is a change too
    }

    $expected = $fields->flatMap(fn ($f) => array_fill(0, 2, ['old' => [$f[1] => 'hidden'], 'attributes' => [$f[1] => 'changed']]))->all();

    expect(Activity::where('log_name', 'settings')->orderBy('id')->get()->map(fn (Activity $a) => $a->attribute_changes->all())->all())->toBe($expected)
        ->and(DB::table('activity_log')->get()->toJson())->not->toContain('hbt17-marker');
});

test('HBA-U11-02: a settings save that fails leaves no audit row; the retry that lands writes exactly one', function () {
    $fail = true;
    Event::listen(SavingSettings::class, function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('hbt17 write failed');
        }
    });

    expect(fn () => app(CodSettings::class)->fill(['enabled' => false])->save())->toThrow(RuntimeException::class);
    expect(Activity::where('log_name', 'settings')->count())->toBe(0)
        ->and(app(CodSettings::class)->refresh()->enabled)->toBeTrue();

    $fail = false;
    app(CodSettings::class)->fill(['enabled' => false])->save();

    expect(Activity::where('log_name', 'settings')->sole()->attribute_changes['attributes'])->toBe(['enabled' => false]);
});

test('HBA-U11-02: the settings audit listener is registered once per event, so a save never writes two rows', function () {
    $raw = Event::getRawListeners();

    expect(collect($raw[SavingSettings::class] ?? [])->filter(fn ($l) => is_string($l) && str_starts_with($l, LogSettingsChange::class)))->toHaveCount(1)
        ->and(collect($raw[SettingsSaved::class] ?? [])->filter(fn ($l) => is_string($l) && str_starts_with($l, LogSettingsChange::class)))->toHaveCount(1);
});

test('HBA-U11-02: a commission basis change writes its own commission row and no duplicate settings row', function () {
    $admin = systemAdmin();
    $admin->forceFill(['is_superadmin' => true])->save();

    Livewire::actingAs($admin->fresh())->test(Commission::class)
        ->set('discountBasis', app(CommissionSettings::class)->basis() === CommissionBasis::Net ? 'gross' : 'net')
        ->call('saveDiscountBasis')->assertHasNoErrors()
        ->set('globalRate', '7.5')
        ->call('saveGlobalRate')->assertHasNoErrors();

    expect(Activity::where('log_name', 'commission')->pluck('description')->all())->toBe(['commission basis changed', 'global commission rate changed'])
        ->and(Activity::where('log_name', 'commission')->pluck('causer_id')->unique()->all())->toBe([$admin->id])
        ->and(Activity::where('log_name', 'settings')->count())->toBe(0);
});

test('iPay88 connection test refuses to run without complete credentials', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Settings::class)
        ->call('testIpay88Connection')
        ->assertDispatched('toast', type: 'error');
});

// ── Staff & roles ───────────────────────────────────────────────────────

test('inviting a staff member assigns the admin role and the chosen permission subset', function () {
    Livewire::actingAs(systemAdmin())
        ->test(Staff::class)
        ->call('startInvite')
        ->set('inviteName', 'Aisha Rahman')
        ->set('inviteEmail', 'aisha@halalbizs.test')
        ->set('invitePermissions', ['cms.manage', 'vouchers.manage'])
        ->call('invite')
        ->assertHasNoErrors();

    $user = User::where('email', 'aisha@halalbizs.test')->sole();

    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->getDirectPermissions()->pluck('name')->sort()->values()->all())
        ->toBe(['cms.manage', 'vouchers.manage']);
});

test('an admin cannot remove their own admin role', function () {
    $admin = systemAdmin();

    Livewire::actingAs($admin)
        ->test(Staff::class)
        ->call('removeAdmin', $admin->id);

    expect($admin->fresh()->hasRole('admin'))->toBeTrue();
});

test('an admin can remove another admin and their direct permissions', function () {
    $admin = systemAdmin();
    $other = User::factory()->create();
    $other->assignRole('admin');
    $other->syncPermissions(['cms.manage']);

    Livewire::actingAs($admin)
        ->test(Staff::class)
        ->call('removeAdmin', $other->id);

    $other = $other->fresh();

    expect($other->hasRole('admin'))->toBeFalse()
        ->and($other->getDirectPermissions())->toBeEmpty();
});

test('permission edits sync the direct permission subset', function () {
    $admin = systemAdmin();
    $other = User::factory()->create();
    $other->assignRole('admin');
    $other->syncPermissions(['cms.manage']);

    Livewire::actingAs($admin)
        ->test(Staff::class)
        ->assertSeeHtml('wire:click="startEditPermissions('.$other->id.')"')
        ->call('startEditPermissions', $other->id)
        ->set('editPermissions', ['orders.manage', 'finance.manage'])
        ->call('savePermissions')
        ->assertHasNoErrors();

    expect($other->fresh()->getDirectPermissions()->pluck('name')->sort()->values()->all())
        ->toBe(['finance.manage', 'orders.manage']);
});

// ── Audit log ───────────────────────────────────────────────────────────

test('the audit log shows a store activity row with causer and diff data', function () {
    $admin = systemAdmin();
    test()->actingAs($admin);

    $store = Store::factory()->create();
    $store->forceFill(['commission_rate' => '7.50'])->save(); // logged: LogsActivity on Store

    Livewire::actingAs($admin)
        ->test(AuditLog::class)
        ->assertSee('Store')
        ->assertSee($admin->name)
        ->set('subjectType', 'Store')
        ->assertSee('Store')
        ->set('subjectType', 'Payout')
        ->assertDontSee('#'.$store->id);

    expect(Activity::where('subject_type', Store::class)->exists())->toBeTrue();
});

// ── Access control ──────────────────────────────────────────────────────

test('non-admins get 403 on every system route', function () {
    test()->seed(RoleSeeder::class);
    $buyer = User::factory()->create();

    foreach (['admin.system.settings', 'admin.system.staff', 'admin.system.audit'] as $route) {
        test()->actingAs($buyer)->get(route($route))->assertForbidden();
    }
});

test('admins can open every system screen', function () {
    test()->seed(CurrencySeeder::class);
    $admin = systemAdmin();

    foreach (['admin.system.settings', 'admin.system.staff', 'admin.system.audit'] as $route) {
        test()->actingAs($admin)->get(route($route))->assertOk();
    }
});
