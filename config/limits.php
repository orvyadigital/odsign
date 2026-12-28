<?php

/*
| Tetos contra abuso (28/12/2026): muito acima do uso normal, não são cota de plano. Quem chega a um deles espera as 24 horas, e a
| equipe do Superadmin é avisada (App\Services\Abuse\MessageCeiling).
*/

return [
    // Mensagens em 24 horas para o mesmo celular e da mesma conta.
    'messages' => [
        'sms' => ['phone' => (int) env('LIMIT_SMS_PER_PHONE', 30), 'account' => (int) env('LIMIT_SMS_PER_ACCOUNT', 1000)],
        'whatsapp' => ['phone' => (int) env('LIMIT_WHATSAPP_PER_PHONE', 100), 'account' => (int) env('LIMIT_WHATSAPP_PER_ACCOUNT', 5000)],
    ],
    // Convites de usuários por conta em 24 horas.
    'user_invites' => (int) env('LIMIT_USER_INVITES', 50),
    // Páginas de um documento: cada uma é lida e remontada antes do envio e na conclusão.
    'pdf_pages' => (int) env('LIMIT_PDF_PAGES', 1000),
];
