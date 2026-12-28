<?php

namespace Tests\Feature;

use App\Mail\EnvelopeNotification;
use App\Models\ActivityLog;
use App\Models\ApiToken;
use App\Models\EmailCode;
use App\Models\User;
use App\Services\Abuse\MessageCeiling;
use App\Services\Auth\AccessConfirmation;
use App\Services\Auth\SecurityNotices;
use App\Services\Auth\TwoFactor;
use App\Services\Pdf\PdfService;
use App\Services\Pdf\TooManyPages;
use App\Services\Verification\EmailCodes;
use App\Services\Verification\VerificationCodes;
use App\Support\RecentPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/** Proteções de 28/12/2026: "Confirme que é você", sessão curta da equipe, tetos contra abuso, avisos e cabeçalhos. */
class SecurityHardeningTest extends TestCase
{
    public function test_a_sensitive_action_asks_who_is_there_and_goes_on_after_the_password(): void
    {
        config(['auth.confirm_minutes' => 15]);
        $user = User::factory()->create(['role' => 'admin', 'password' => 'senha-certa', 'phone_verified_at' => now()]);
        $this->actingAs($user);

        $this->post(route('settings.tokens.store'), ['name' => 'ERP'])->assertStatus(423)->assertJsonPath('confirm.method', 'password');
        $this->assertSame(0, ApiToken::count());
        $this->postJson(route('access.confirm'), ['current_password' => 'errada'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->postJson(route('access.confirm'), ['current_password' => 'senha-certa'])->assertOk();
        $this->post(route('settings.tokens.store'), ['name' => 'ERP'])->assertRedirect();
        $this->assertSame(1, ApiToken::count());

        $this->travel(16)->minutes();
        $this->withSession([AccessConfirmation::SESSION => time() - 16 * 60])->post(route('settings.tokens.store'), ['name' => 'Outro'])->assertStatus(423);
    }

    /** Criar e mudar usuários e webhooks também abrem a conta a outra pessoa. */
    public function test_users_and_webhooks_ask_who_is_there(): void
    {
        config(['auth.confirm_minutes' => 15]);
        $admin = User::factory()->create(['role' => 'admin', 'phone_verified_at' => now()]);
        $other = User::factory()->create(['account_id' => $admin->account_id]);
        $this->actingAs($admin);
        $this->post(route('settings.users.store'), ['name' => 'Intruso', 'email' => 'intruso@teste.test', 'role' => 'admin'])->assertStatus(423);
        $this->put(route('settings.users.update', $other), ['role' => 'admin'])->assertStatus(423);
        $this->post(route('settings.users.password-link', $other))->assertStatus(423);
        $this->delete(route('settings.users.destroy', $other))->assertStatus(423);
        $this->assertSame(2, User::where('account_id', $admin->account_id)->count());
    }

    /** O celular recebe o código das duas etapas: passá-lo a outro número pede o código, e não só a senha. */
    public function test_changing_the_phone_asks_for_the_second_factor(): void
    {
        config(['auth.confirm_minutes' => 15]);
        $user = User::factory()->create(['phone' => '5511999990000', 'phone_verified_at' => now()]);
        $this->actingAs($user)->post(route('phone.send'), ['phone' => '(11) 98888-0000'])->assertSessionHasErrors('current_password');
        $user->forceFill(['two_factor_method' => TwoFactor::WHATSAPP, 'two_factor_confirmed_at' => now()])->save();
        $this->post(route('phone.send'), ['phone' => '(11) 98888-0000', 'current_password' => 'password'])->assertStatus(423)->assertJsonPath('confirm.method', TwoFactor::WHATSAPP);
    }

    /** Os erros da senha atual somam de todas as telas que a pedem. */
    public function test_wrong_current_passwords_stop_across_the_screens(): void
    {
        config(['auth.confirm_minutes' => 15]);
        $user = User::factory()->create(['password' => 'senha-certa', 'phone_verified_at' => now()]);
        $this->actingAs($user);
        $change = fn (string $current) => $this->from(route('settings.security'))->put(route('settings.password.update'), ['current_password' => $current, 'password' => 'outra-senha', 'password_confirmation' => 'outra-senha']);
        for ($i = 0; $i < RecentPassword::MAX_ATTEMPTS; $i++) {
            $change('errada')->assertSessionHasErrors(['current_password' => 'Senha atual incorreta.']);
        }
        $change('senha-certa')->assertSessionHasErrors('current_password');
        $this->postJson(route('access.confirm'), ['current_password' => 'senha-certa'])->assertUnprocessable();
        $this->assertTrue(Hash::check('senha-certa', $user->fresh()->password));
        $this->travel(11)->minutes();
        $change('senha-certa')->assertSessionHasNoErrors();
    }

    /** "Acessar como" não é entrada do cliente: quem nunca entrou continua convidado. */
    public function test_impersonating_does_not_count_as_the_clients_access(): void
    {
        $admin = User::factory()->superadmin()->create();
        $client = User::factory()->create(['last_login_at' => null, 'phone_verified_at' => now()]);
        $this->actingAs($admin)->post(route('superadmin.impersonate', $client))->assertRedirect(route('home'));
        $this->assertNull($client->fresh()->last_login_at);
        $this->assertSame(0, ActivityLog::where('action', 'login')->count());
        $this->assertSame(1, ActivityLog::where('action', 'impersonate_start')->count());
    }

    public function test_who_has_no_password_confirms_with_a_code_by_email(): void
    {
        Mail::fake();
        config(['auth.confirm_minutes' => 15]);
        $user = User::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($user)->postJson(route('access.code'))->assertOk();
        $code = '';
        Mail::assertSent(EnvelopeNotification::class, function (EnvelopeNotification $m) use (&$code) {
            $code = (string) $m->code;

            return true;
        });
        $this->postJson(route('access.confirm'), ['code' => $code])->assertOk();
        $this->assertNotNull(EmailCode::where('purpose', AccessConfirmation::PURPOSE)->first()->consumed_at);
    }

    public function test_the_team_signs_in_again_after_the_time_and_uses_only_the_authenticator(): void
    {
        config(['auth.superadmin_session' => ['hours' => 12, 'idle_minutes' => 90]]);
        $admin = User::factory()->superadmin()->create();
        $fresh = ['superadmin.since' => time(), 'superadmin.seen' => time()];
        $this->actingAs($admin)->withSession($fresh)->get(route('superadmin.dashboard'))->assertOk();
        $this->withSession(['superadmin.since' => time() - 13 * 3600, 'superadmin.seen' => time()])->get(route('superadmin.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        config(['auth.two_factor.superadmin' => true, 'auth.two_factor.superadmin_totp' => true]);
        $admin->forceFill(['two_factor_method' => TwoFactor::WHATSAPP, 'two_factor_confirmed_at' => now(), 'phone' => '5511999990000', 'phone_verified_at' => now()])->save();
        $this->assertTrue(TwoFactor::missing($admin));
        $this->assertFalse(app(TwoFactor::class)->whatsappAvailable($admin));
    }

    public function test_impersonation_ends_when_the_member_loses_the_access(): void
    {
        $admin = User::factory()->superadmin()->create();
        $client = User::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($admin)->post(route('superadmin.impersonate', $client))->assertRedirect(route('home'));
        $admin->forceFill(['is_superadmin' => false])->save();
        $this->get(route('home'))->assertRedirect(route('login.start'));
        $this->assertGuest();
    }

    public function test_wrong_second_factors_stop_for_the_day_and_a_new_password_frees_them(): void
    {
        $user = User::factory()->create(['two_factor_method' => TwoFactor::TOTP, 'two_factor_secret' => 'GEZDGNBVGY3TQOJQ', 'two_factor_confirmed_at' => now()]);
        for ($i = 0; $i < TwoFactor::MAX_ERRORS_PER_DAY; $i++) {
            $this->travel(6)->minutes();
            try {
                app(TwoFactor::class)->verify($user, 'errado-'.$i);
            } catch (ValidationException) {
            }
        }
        $this->travel(6)->minutes();
        try {
            app(TwoFactor::class)->verify($user, 'errado');
            $this->fail('O teto do dia não segurou.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Muitos códigos errados hoje', $e->getMessage());
        }
        TwoFactor::passwordCreated($user);
        $this->expectExceptionMessage('Código incorreto');
        app(TwoFactor::class)->verify($user, 'errado');
    }

    public function test_codes_have_a_ceiling_per_day(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        for ($i = 0; $i < VerificationCodes::MAX_PER_DAY; $i++) {
            app(EmailCodes::class)->send('password', $user, $user->email);
            $this->travel(16)->minutes();
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Muitos códigos pedidos hoje');
        app(EmailCodes::class)->send('password', $user, $user->email);
    }

    public function test_messages_have_a_ceiling_per_phone_and_per_account(): void
    {
        config(['limits.messages.sms' => ['phone' => 2, 'account' => 3]]);
        $account = User::factory()->create()->account;
        $this->assertNull(MessageCeiling::take('sms', '5511999990000', $account));
        $this->assertNull(MessageCeiling::take('sms', '+55 11 99999-0000', $account));
        $this->assertStringContainsString('Este celular', (string) MessageCeiling::take('sms', '5511999990000', $account));
        $this->assertNull(MessageCeiling::take('sms', '5511999990001', $account));
        $this->assertStringContainsString('A conta', (string) MessageCeiling::take('sms', '5511999990002', $account));
        $this->assertNull(MessageCeiling::take('whatsapp', '5511999990002', $account), 'cada canal tem a própria conta');
    }

    public function test_a_document_with_too_many_pages_is_refused(): void
    {
        config(['limits.pdf_pages' => 1]);
        $pdf = new \TCPDF;
        $pdf->AddPage();
        $pdf->AddPage();
        $path = app(PdfService::class)->tempFile('paginas');
        file_put_contents($path, $pdf->Output('', 'S'));
        $this->expectException(TooManyPages::class);
        app(PdfService::class)->inspect($path);
    }

    public function test_the_person_is_told_about_a_new_network_only_once(): void
    {
        Mail::fake();
        config(['auth.security_notices' => true]);
        $user = User::factory()->create(['last_login_at' => now()->subDay()]);
        $this->app['request']->server->set('REMOTE_ADDR', '203.0.113.9');
        SecurityNotices::signedIn($user, 'password');
        SecurityNotices::signedIn($user, 'password');
        Mail::assertQueued(EnvelopeNotification::class, 1);
    }

    public function test_pages_carry_the_content_policy_and_the_report_keeps_no_address(): void
    {
        $page = $this->get(route('login'));
        $page->assertHeader('Permissions-Policy');
        $this->assertStringContainsString("object-src 'none'", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'self'", (string) $page->headers->get('Content-Security-Policy-Report-Only'));
        $this->postJson(route('csp.report'), ['csp-report' => ['document-uri' => 'https://app.odsign.com.br/s/segredo', 'effective-directive' => 'script-src', 'blocked-uri' => 'https://exemplo.com/a.js']])->assertNoContent();
    }
}
