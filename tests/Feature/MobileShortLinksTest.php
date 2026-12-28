<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ApiToken;
use App\Models\Plan;
use App\Models\ShortUrl;
use App\Models\User;
use Database\Seeders\PlanCatalogSeeder;
use Tests\Concerns\MakesShortLinks;
use Tests\TestCase;

/** Links curtos nos apps do celular (28/12/2026): as regras da página do site, sem falar de plano, preço nem fatura. */
class MobileShortLinksTest extends TestCase
{
    use MakesShortLinks;

    protected const URL = 'https://www.exemplo.com.br/pagina?a=1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->linksOn();
    }

    /** @param  array<string, mixed>  $plan */
    protected function customer(array $plan = []): User
    {
        $plan = Plan::factory()->create($plan + ['max_short_links_month' => 3, 'max_custom_links' => 1]);

        return User::factory()->create(['account_id' => Account::factory()->create(['plan_id' => $plan->id])->id]);
    }

    protected function as(User $user): static
    {
        // O usuário do pedido anterior fica guardado na autenticação do teste.
        auth()->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.ApiToken::issue($user, 'App do celular (iPhone)', 'device')[1], 'Accept' => 'application/json']);
    }

    protected function neutral(?string $text): void
    {
        $this->assertDoesNotMatchRegularExpression('/plano|preço|fatura|cobrança|R\$/iu', (string) $text);
    }

    public function test_create_list_retarget_and_delete(): void
    {
        $user = $this->customer();
        $id = $this->as($user)->postJson('/api/app/links', ['url' => self::URL])->assertCreated()->assertJsonPath('data.can_edit', false)->json('data.id');
        $custom = $this->postJson('/api/app/links', ['url' => self::URL, 'ending' => 'Loja da Ana'])->assertCreated()
            ->assertJsonPath('data.label', 'ods.li/loja-da-ana')->assertJsonPath('data.can_edit', true)->json('data.id');
        $this->getJson('/api/app/links')->assertOk()->assertJsonPath('data.*.id', [$custom, $id])->assertJsonPath('meta.total', 2);
        $this->getJson('/api/app/links?q=loja-da')->assertOk()->assertJsonPath('data.*.id', [$custom]);
        $this->getJson('/api/app/links/standing')->assertOk()->assertJsonPath('data.summary', '1 de 3 links curtos neste mês. 1 de 1 final personalizado.')->assertJsonPath('data.refusal.link', null);

        $this->putJson("/api/app/links/{$custom}", ['url' => 'https://www.exemplo.com.br/nova'])->assertOk()->assertJsonPath('data.url', 'https://www.exemplo.com.br/nova');
        $this->putJson("/api/app/links/{$id}", ['url' => self::URL])->assertStatus(422)->assertJsonValidationErrors('url');
        $this->postJson('/api/app/links', ['url' => 'javascript:alert(1)'])->assertStatus(422)->assertJsonValidationErrors('url');
        $this->deleteJson("/api/app/links/{$id}")->assertOk();
        $this->assertSame([$custom], ShortUrl::pluck('id')->all());
    }

    public function test_who_can_create_change_and_see(): void
    {
        $admin = $this->customer();
        $link = $this->short($admin, self::URL, 'minha-loja');
        $viewer = User::factory()->role('viewer')->create(['account_id' => $admin->account_id]);
        $this->as($viewer)->getJson('/api/app/links')->assertOk()->assertJsonPath('data.0.manages', false)->assertJsonPath('data.0.can_edit', false);
        $this->getJson('/api/app/links/standing')->assertJsonPath('data.can_create', false);
        $this->postJson('/api/app/links', ['url' => self::URL])->assertForbidden();
        $this->putJson("/api/app/links/{$link->id}", ['url' => self::URL])->assertForbidden();
        $this->deleteJson("/api/app/links/{$link->id}")->assertForbidden();

        // De outra conta, o link não existe.
        $this->as($this->customer())->getJson('/api/app/links')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson("/api/app/links/{$link->id}")->assertNotFound();

        $this->linksOn(false);
        $this->as($admin)->getJson('/api/app/links')->assertForbidden();
        $this->getJson('/api/app/me')->assertJsonPath('data.features.short_links.available', false);
    }

    public function test_the_refusals_do_not_mention_the_plan(): void
    {
        $user = $this->customer(['max_short_links_month' => 1, 'max_custom_links' => 0]);
        $this->as($user)->postJson('/api/app/links', ['url' => self::URL])->assertCreated();
        $refusal = $this->getJson('/api/app/links/standing')->assertOk()->json('data.refusal');
        $this->assertStringContainsString('dia 1º', $refusal['link']);
        $this->neutral($refusal['link']);
        $this->neutral($refusal['custom']);
        $this->neutral($this->postJson('/api/app/links', ['url' => self::URL, 'ending' => 'minha-loja'])->assertStatus(422)->assertJsonValidationErrors('ending')->json('message'));

        $full = $this->customer();
        $this->short($full, self::URL, 'outra-loja');
        $this->assertSame('A conta tem 1 final personalizado por vez. Exclua um para criar outro.', $this->as($full)->getJson('/api/app/links/standing')->json('data.refusal.custom'));
    }

    /** No Pague pelo uso, o final é cobrado por mês e pede a confirmação do preço: nos apps, só o link comum. */
    public function test_pay_per_use_only_creates_the_ending_on_the_site(): void
    {
        $this->seed(PlanCatalogSeeder::class);
        $user = User::factory()->create();
        $user->account->update(['plan_id' => Plan::where('usage_based', true)->firstOrFail()->id]);
        $this->as($user)->postJson('/api/app/links', ['url' => self::URL, 'ending' => 'minha-loja'])->assertStatus(422)->assertJsonValidationErrors('ending');
        $this->assertSame(0, ShortUrl::count());
        $standing = $this->getJson('/api/app/links/standing')->assertOk()->json('data');
        $this->neutral($standing['refusal']['custom'].$standing['summary'].$standing['custom_note']);
    }
}
