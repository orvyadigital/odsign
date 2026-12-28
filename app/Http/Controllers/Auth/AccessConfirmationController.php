<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\AccessConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A janela "Confirme que é você": enviar o código e conferir a senha ou o código (AccessConfirmation). */
class AccessConfirmationController extends Controller
{
    public function __construct(protected AccessConfirmation $access) {}

    public function code(Request $request): JsonResponse
    {
        $this->own($request);

        return response()->json(['resend_in' => $this->access->send($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->own($request);
        $data = $request->validate(['current_password' => ['nullable', 'string', 'max:200'], 'code' => ['nullable', 'string', 'max:20']], [], ['current_password' => 'senha', 'code' => 'código']);
        $this->access->confirm($request, $request->user(), $data['current_password'] ?? null, $data['code'] ?? null);

        return response()->json(['confirmed' => true]);
    }

    protected function own(Request $request): void
    {
        abort_if($request->session()->has('impersonator_id'), 403, 'No "acessar como", só dá para consultar.');
    }
}
