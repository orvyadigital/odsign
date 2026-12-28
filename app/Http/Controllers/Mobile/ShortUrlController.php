<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ShortUrlController as WebLinks;
use App\Models\ShortUrl;
use App\Models\User;
use App\Services\Billing\PlanCatalog;
use App\Services\Links\ShortUrls;
use App\Support\NameSearch;
use App\Support\ShortLink;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\ValidationException;

/**
 * Links curtos no app do celular (28/12/2026; docs/modulos/links-curtos.md), com as regras da página do site (ShortUrls): a conta toda vê a
 * lista; cria e troca o destino quem envia envelopes; troca e exclui quem criou ou o administrador.
 *
 * Os apps não falam de plano, preço nem fatura (MobileApp): as recusas saem neutras. O final personalizado do Pague pelo uso, cobrado por mês,
 * pede a confirmação do preço e por isso só nasce no site.
 */
class ShortUrlController extends Controller implements HasMiddleware
{
    public const PER_PAGE = 30;

    protected const CLOSED = 'A conta não pode criar links curtos no momento. Fale com o administrador da conta.';

    protected const NO_ENDING = 'O final personalizado não está disponível no app para esta conta.';

    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            abort_unless($request->user()?->account_id, 403, 'Os links curtos pertencem a uma conta.');
            abort_unless(app(ShortUrls::class)->available($request->user()), 403, 'Os links curtos não estão disponíveis para esta conta.');

            return $next($request);
        }];
    }

    public function index(Request $request, ShortUrls $urls): JsonResponse
    {
        $user = $request->user();
        $q = NameSearch::typed($request);
        $page = ShortUrl::query()->with('user:id,name')->when($q !== '', fn ($links) => $links->search($q))->latest('id')->paginate(self::PER_PAGE);
        $paused = $urls->pausedCustoms($user->account);

        return response()->json([
            'data' => collect($page->items())->map(fn (ShortUrl $link) => $this->row($link, $user, in_array($link->id, $paused, true)))->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** O que a conta já criou e o que ainda pode criar, com as frases prontas para a tela. */
    public function standing(Request $request, ShortUrls $urls): JsonResponse
    {
        $user = $request->user();
        $standing = $urls->standing($user->account);
        ['links' => $links, 'custom' => $custom] = $standing;
        $refusal = $this->refusal($user, $urls, true);
        $count = fn (int $n, string $one, string $many) => PlanCatalog::number($n).' '.($n === 1 ? $one : $many);

        return response()->json(['data' => [
            'domain' => ShortLink::domain(),
            'can_create' => $user->can('send'),
            'refusal' => ['link' => $this->refusal($user, $urls, false), 'custom' => $refusal],
            'custom_note' => $refusal ?? ($custom['limit'] === null ? null : 'A conta tem até '.$count($custom['limit'], 'final personalizado', 'finais personalizados').' por vez, além dos links do mês.'),
            'summary' => collect([
                $links['limit'] === null ? $count($links['used'], 'link curto', 'links curtos').' neste mês.' : PlanCatalog::number($links['used']).' de '.$count($links['limit'], 'link curto', 'links curtos').' neste mês.',
                $custom['limit'] ? PlanCatalog::number($custom['used']).' de '.$count($custom['limit'], 'final personalizado', 'finais personalizados').'.' : null,
            ])->filter()->implode(' '),
        ]]);
    }

    /** O final digitado está livre? Também diz como ele fica no link. */
    public function ending(Request $request, ShortUrls $urls): JsonResponse
    {
        try {
            return response()->json(['data' => ['ending' => $urls->ending(NameSearch::typed($request, 'ending'), $request->user()->account), 'problem' => null]]);
        } catch (ValidationException $e) {
            return response()->json(['data' => ['ending' => null, 'problem' => $e->getMessage()]]);
        }
    }

    public function store(Request $request, ShortUrls $urls): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('send'), 403, 'Só quem envia envelopes pode criar links curtos.');
        $data = $request->validate(WebLinks::urlRule() + ['ending' => ['nullable', 'string', 'max:100']], [], ['url' => 'endereço', 'ending' => 'final do link']);
        $custom = filled($data['ending'] ?? null);
        if ($refusal = $this->refusal($user, $urls, $custom)) {
            throw ValidationException::withMessages([$custom ? 'ending' : 'url' => $refusal]);
        }
        try {
            $link = $urls->create($user, $data['url'], $data['ending'] ?? null);
        } catch (ValidationException $e) {
            // O limite pode acabar entre a conferência e a criação: a frase do site, que fala do plano, também sai neutra aqui.
            throw ValidationException::withMessages(collect($e->errors())->map(fn (array $list) => array_map(fn (string $m) => self::neutral($m, $custom), $list))->all());
        }

        return response()->json(['message' => 'Link curto criado.', 'data' => $this->row($link->load('user:id,name'), $user, false)], 201);
    }

    public function update(Request $request, ShortUrl $link, ShortUrls $urls): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('send') && WebLinks::manages($user, $link), 403, 'Só quem criou o link ou um administrador da conta pode mudá-lo.');
        $urls->retarget($link, $request->validate(WebLinks::urlRule(), [], ['url' => 'endereço'])['url']);
        $link = $link->fresh('user') ?? abort(404);

        return response()->json(['message' => 'Destino trocado.', 'data' => $this->row($link, $user, in_array($link->id, $urls->pausedCustoms($user->account), true))]);
    }

    public function destroy(Request $request, ShortUrl $link, ShortUrls $urls): JsonResponse
    {
        abort_unless(WebLinks::manages($request->user(), $link), 403, 'Só quem criou o link ou um administrador da conta pode excluí-lo.');
        $urls->delete($link);

        return response()->json(['message' => 'Link curto excluído.']);
    }

    /** O link como na lista do site e se esta pessoa pode trocar o destino dele. @return array<string, mixed> */
    protected function row(ShortUrl $link, User $user, bool $paused): array
    {
        $row = WebLinks::present($link, $user, $paused);

        return $row + ['can_edit' => $link->custom && $row['manages'] && $user->can('send') && $row['situation'] !== 'blocked'];
    }

    protected function refusal(User $user, ShortUrls $urls, bool $custom): ?string
    {
        $account = $user->account;
        $refusal = $urls->refusal($account, $custom);

        return $refusal === null && $custom && $urls->standing($account)['prices'] !== null ? self::NO_ENDING : self::neutral($refusal, $custom);
    }

    /** A recusa do site (ShortUrls::refusal) sem plano, preço nem fatura. */
    protected static function neutral(?string $message, bool $custom): ?string
    {
        return match (true) {
            $message === null => null,
            str_starts_with($message, 'O seu plano inclui ') => 'A conta tem '.mb_substr($message, mb_strlen('O seu plano inclui ')),
            str_starts_with($message, 'Até a primeira fatura') => 'O limite de links curtos deste mês já foi atingido.',
            $custom && str_starts_with($message, 'O seu plano não inclui') => self::NO_ENDING,
            preg_match('/plano|preço|fatura|cobrança|R\$/iu', $message) === 1 => self::CLOSED,
            default => $message,
        };
    }
}
