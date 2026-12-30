<?php

namespace Tests\Feature;

use App\Models\Feature;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingReminders;
use App\Services\Billing\PixAutomatic;
use App\Services\FeatureManager;
use App\Services\Support\SupportTools;
use Illuminate\Support\Carbon;
use Tests\Concerns\BillsWithAsaas;
use Tests\TestCase;

/** Pix Automático: a oferta no QR Code da contratação, a autorização no banco e o débito das mensalidades, tudo pelos avisos do Asaas. */
class PixAutomaticTest extends TestCase
{
    use BillsWithAsaas;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->billing();
        $this->enable(true);
        $this->admin = $this->customer();
    }

    protected function enable(bool $on): void
    {
        Feature::updateOrCreate(['key' => PixAutomatic::FEATURE], ['name' => 'Pix Automático', 'area' => 'app', 'default_enabled' => $on]);
        app(FeatureManager::class)->flush();
    }

    protected function notify(string $event, array $data): void
    {
        $this->postJson(route('webhooks.asaas'), ['id' => 'evt_1', 'event' => 'PIX_AUTOMATIC_RECURRING_'.$event] + $data, ['asaas-access-token' => 'tok-123'])->assertOk();
    }

    protected function authorization(Subscription $sub, string $event, array $extra = []): void
    {
        $this->notify('AUTHORIZATION_'.$event, ['authorization' => $extra + ['id' => 'aut-1', 'subscriptionId' => $sub->asaas_subscription_id, 'customerId' => $sub->account->asaas_customer_id]]);
    }

    protected function instruction(Payment $fee, string $event, string $id = 'ins-1'): void
    {
        $this->notify('PAYMENT_INSTRUCTION_'.$event, ['paymentInstruction' => ['id' => $id, 'paymentId' => $fee->asaas_payment_id, 'authorization' => ['id' => 'aut-1']]]);
    }

    /** Contratou no Pix e autorizou no banco. */
    protected function authorized(string $plan = 'Team'): Subscription
    {
        $sub = $this->contract($this->admin, $plan);
        $this->authorization($sub, 'ACTIVATED');
        $this->nextDay(3);

        return $sub->fresh();
    }

    protected function fee(Subscription $sub): Payment
    {
        return $sub->openFees()->orderBy('due_date')->firstOrFail();
    }

    protected function page(): array
    {
        return $this->actingAs($this->admin->fresh())->get(route('settings.plan'))->viewData('page')['props'];
    }

    protected function modes(): array
    {
        return array_column($this->asaas->subscriptions, 'pixAutomaticAuthorizationMode');
    }

    public function test_it_is_off_until_the_owner_turns_it_on(): void
    {
        $this->enable(false);
        $order = $this->order($this->admin, 'Team')->assertOk()->json('order');
        $this->assertSame([['DISABLED'], false], [$this->modes(), $order['pix_auto']]);
        $this->assertNull(Subscription::find($order['id'])->pix_auto_status);
    }

    public function test_the_offer_goes_only_in_pix_orders(): void
    {
        $this->assertTrue($this->order($this->admin, 'Team')->assertOk()->json('order.pix_auto'));
        $this->assertFalse($this->order($this->admin, 'Team', 'boleto')->assertOk()->json('order.pix_auto'));
        $this->order($this->admin, 'Team', 'credit_card')->assertOk();
        $this->assertSame(['OPTIONAL', 'DISABLED', null], $this->modes());
    }

    public function test_an_asaas_account_without_it_sells_as_before(): void
    {
        $this->asaas->pixAutomatic = false;
        $this->assertFalse($this->order($this->admin, 'Team')->assertOk()->json('order.pix_auto'));
    }

    public function test_paying_without_authorizing_changes_nothing(): void
    {
        $sub = $this->contract($this->admin, 'Team');
        $this->nextDay(3);
        $this->assertFalse($this->page()['subscription']['pix_auto']);
        $this->assertFalse(BillingReminders::automatic($this->fee($sub)));
    }

    public function test_once_authorized_the_fees_are_debited_and_need_no_reminder(): void
    {
        $sub = $this->authorized();
        $fee = $this->fee($sub);
        $this->assertSame(['aut-1', 'active'], [$sub->pix_auto_id, $sub->pix_auto_status]);
        $this->assertTrue(BillingReminders::automatic($fee));
        $props = $this->page();
        $this->assertSame([true, 'pix'], [$props['subscription']['pix_auto'], $props['subscription']['method']]);
        $this->assertSame([true], array_column(array_filter($props['payments'], fn ($p) => $p['id'] === $fee->id), 'debit'));

        $this->instruction($fee, 'CREATED');
        $this->instruction($fee, 'SCHEDULED');
        $this->instruction($fee, 'CREATED');
        $this->assertSame('scheduled', $fee->fresh()->pix_debit);
        $this->asaas->pay($fee->asaas_payment_id);
        $this->deliver();
        $this->assertSame('received', $fee->fresh()->status);
        $this->assertNotContains('billing.pix_refused', $this->bell($this->admin));
    }

    public function test_events_out_of_order_or_repeated_do_not_go_back(): void
    {
        $sub = $this->contract($this->admin, 'Team');
        foreach (['ACTIVATED', 'CREATED', 'ACTIVATED'] as $event) {
            $this->authorization($sub, $event);
        }
        $this->assertSame('active', $sub->fresh()->pix_auto_status);
        $this->authorization($sub, 'CANCELLED', ['cancellationReason' => 'REQUESTED_BY_PAYER_USER']);
        $this->authorization($sub, 'ACTIVATED');
        $this->assertSame('canceled', $sub->fresh()->pix_auto_status);
    }

    public function test_the_end_of_an_old_one_does_not_end_the_one_in_force(): void
    {
        $sub = $this->authorized();
        $this->authorization($sub, 'CANCELLED', ['id' => 'aut-0', 'cancellationReason' => 'REQUESTED_BY_PAYER_USER']);
        $this->assertSame(['aut-1', 'active'], [$sub->fresh()->pix_auto_id, $sub->fresh()->pix_auto_status]);

        $fee = $this->fee($sub);
        $this->instruction($fee, 'SCHEDULED');
        $this->instruction($fee, 'CANCELLED');
        $this->instruction($fee, 'CREATED', 'ins-2');
        $this->instruction($fee, 'REFUSED');
        $this->assertSame(['ins-2', 'created'], [$fee->fresh()->pix_debit_id, $fee->fresh()->pix_debit]);
    }

    public function test_on_the_day_of_the_debit_the_fee_has_no_pay_link(): void
    {
        $sub = $this->authorized();
        $fee = $this->fee($sub);
        $fee->update(['invoice_url' => 'https://asaas.test/i/1']);
        $link = fn () => collect($this->page()['payments'])->firstWhere('id', $fee->id)['invoice_url'];
        $this->instruction($fee, 'SCHEDULED');
        $this->assertNotNull($link());
        // 22h da véspera em Brasília: o Asaas não desfaz mais o débito.
        Carbon::setTestNow($fee->due_date->copy()->setTime(0, 59));
        $this->assertNotNull($link());
        Carbon::setTestNow($fee->due_date->copy()->setTime(1, 0));
        $this->assertNull($link());
        Carbon::setTestNow($fee->due_date->copy()->setTime(15, 0));
        $this->assertNull($link());
        $this->assertTrue($this->page()['cancellation']['debiting']);

        // No chat e no reenvio pela equipe, também sem o link.
        $chat = fn (string $tool) => json_encode(app(SupportTools::class)->run($tool, $this->admin->fresh(), ['cobranca_id' => (string) $fee->id], 'conversa-1'), JSON_UNESCAPED_SLASHES);
        foreach (['odsign_cobrancas', 'odsign_segunda_via'] as $tool) {
            $this->assertStringNotContainsString('asaas.test/i/1', $chat($tool));
        }
        $this->actingAs(User::factory()->superadmin()->create())->post(route('superadmin.billing.resend', $fee->id))->assertSessionHas('error');
        $this->post(route('superadmin.billing.cancel', $fee->id))->assertSessionHas('error');
        $this->assertSame('pending', $fee->fresh()->status);

        // Trocar a forma ou o plano não desfaz esse débito: espera.
        $this->actingAs($this->admin->fresh())->post(route('settings.plan.method'), ['method' => 'boleto'])->assertSessionHas('error');
        $this->assertSame('active', $sub->fresh()->pix_auto_status);
        $sub->update(['pix_auto_status' => 'canceled']);
        $this->assertNull($link());
        $this->assertTrue(BillingReminders::automatic($fee->fresh()));
        $sub->update(['pix_auto_status' => 'active']);

        $this->instruction($fee, 'REFUSED');
        $this->assertNotNull($link());
    }

    public function test_a_fee_about_to_be_due_without_a_debit_keeps_link_and_reminder(): void
    {
        $sub = $this->authorized();
        $fee = $this->fee($sub);
        $fee->update(['invoice_url' => 'https://asaas.test/i/1']);
        Carbon::setTestNow($fee->due_date->copy()->subDay()->setTime(15, 0));
        $row = collect($this->page()['payments'])->firstWhere('id', $fee->id);
        $this->assertSame(['https://asaas.test/i/1', false], [$row['invoice_url'], $row['debit']]);
        $this->assertFalse(BillingReminders::automatic($fee->fresh()));
    }

    public function test_events_of_someone_else_or_incomplete_are_ignored(): void
    {
        $sub = $this->contract($this->admin, 'Team');
        $this->authorization($sub, 'ACTIVATED', ['customerId' => 'cus_outro']);
        $this->authorization($sub, 'ACTIVATED', ['subscriptionId' => 'sub_desconhecida']);
        $this->authorization($sub, 'ACTIVATED', ['subscriptionId' => null]);
        $this->notify('AUTHORIZATION_ACTIVATED', ['authorization' => 'texto']);
        $this->notify('PAYMENT_INSTRUCTION_REFUSED', ['paymentInstruction' => ['paymentId' => 'pay_desconhecida']]);
        $this->notify('ELIGIBILITY_UPDATED', ['eligibility' => ['status' => 'INELIGIBLE']]);
        $this->notify('OUTRO', []);
        $this->assertSame('created', $sub->fresh()->pix_auto_status);
    }

    public function test_a_refused_debit_warns_once_and_brings_the_reminder_back(): void
    {
        $sub = $this->authorized();
        $fee = $this->fee($sub);
        $this->instruction($fee, 'REFUSED');
        $this->instruction($fee, 'REFUSED');
        $this->work();
        $this->assertNotContains('billing.pix_refused', $this->bell($this->admin), 'espera o aviso do pagamento');
        Carbon::setTestNow(now()->addMinutes(11));
        $this->work();
        $this->assertSame(1, count(array_keys($this->bell($this->admin), 'billing.pix_refused')));
        $this->assertFalse(BillingReminders::automatic($fee->fresh()));
        $this->assertTrue($this->page()['subscription']['pix_auto'], 'as próximas continuam');
    }

    public function test_paying_another_way_undoes_the_debit_without_a_warning(): void
    {
        $sub = $this->authorized();
        $fee = $this->fee($sub);
        $this->instruction($fee, 'CANCELLED');
        $this->asaas->pay($fee->asaas_payment_id);
        $this->deliver();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->work();
        $this->assertNotContains('billing.pix_refused', $this->bell($this->admin));
    }

    public function test_turned_off_at_the_bank_the_account_is_told_and_pays_as_before(): void
    {
        $sub = $this->authorized();
        $this->authorization($sub, 'CANCELLED', ['cancellationReason' => 'REQUESTED_BY_PAYER_USER']);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->work();
        $this->assertContains('billing.pix_off', $this->bell($this->admin));
        $this->assertFalse($this->page()['subscription']['pix_auto']);
        $this->assertFalse(BillingReminders::automatic($this->fee($sub)));
        $this->assertSame('active', $sub->fresh()->status);
    }

    public function test_what_we_end_does_not_warn(): void
    {
        $sub = $this->authorized('Business');
        $this->actingAs($this->admin->fresh())->post(route('settings.plan.change'), ['plan_id' => $this->plans['Team']->id])->assertSessionHas('success');
        $this->assertSame('canceled', $sub->fresh()->pix_auto_status);
        // O aviso do Asaas pode chegar antes de a mudança terminar aqui.
        $sub->fresh()->update(['pix_auto_status' => 'active']);
        $this->authorization($sub, 'CANCELLED', ['cancellationReason' => 'REQUESTED_BY_RECEIVER_USER']);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->work();
        $this->assertNotContains('billing.pix_off', $this->bell($this->admin));
    }

    public function test_ended_in_the_asaas_panel_the_account_is_told(): void
    {
        $sub = $this->authorized();
        $this->authorization($sub, 'CANCELLED', ['cancellationReason' => 'REQUESTED_BY_RECEIVER_USER']);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->work();
        $this->assertContains('billing.pix_off', $this->bell($this->admin));
    }

    public function test_changing_to_boleto_or_canceling_ends_it(): void
    {
        $sub = $this->authorized();
        $this->actingAs($this->admin->fresh())->post(route('settings.plan.method'), ['method' => 'boleto'])->assertSessionHas('success');
        $this->assertSame('canceled', $sub->fresh()->pix_auto_status);

        $sub->update(['pix_auto_status' => 'active', 'billing_type' => 'PIX']);
        $this->actingAs($this->admin->fresh())->post(route('settings.plan.cancel-subscription'))->assertSessionHas('success');
        $this->assertSame('canceled', $sub->fresh()->pix_auto_status);
    }
}
