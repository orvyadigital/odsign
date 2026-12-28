<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * O navegador conta o que a política de conteúdo (App\Support\ContentPolicy) barraria. Guarda só a regra e o site do recurso, uma vez
 * por dia cada, nunca o endereço da página: ele leva o token de quem assina.
 */
class CspReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $body = json_decode(substr($request->getContent(), 0, 8192), true);
        $report = is_array($body) && is_array($body['csp-report'] ?? null) ? $body['csp-report'] : [];
        $rule = preg_replace('/[^a-z-]/', '', (string) (is_scalar($r = $report['effective-directive'] ?? $report['violated-directive'] ?? '') ? $r : ''));
        $blocked = is_scalar($b = $report['blocked-uri'] ?? '') ? (string) $b : '';
        $from = parse_url($blocked, PHP_URL_HOST) ?: (preg_match('/^[a-z-]{1,20}$/', $blocked) ? $blocked : 'outro');
        // Extensões do navegador da pessoa também geram relatos, e não dizem nada do app.
        if ($rule !== '' && ! preg_match('/^(chrome|moz|safari)[a-z-]*extension/', $blocked) && Cache::add('csp:'.md5($rule.$from), 1, now()->addDay())) {
            Log::warning('Política de conteúdo: a tela usa o que ela barraria', ['rule' => mb_substr((string) $rule, 0, 40), 'from' => mb_substr((string) $from, 0, 100)]);
        }

        return response()->noContent();
    }
}
