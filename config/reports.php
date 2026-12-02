<?php

return [
    'max_documents' => 10000,
    'max_days' => 366,
    'vat_account' => '21090101',
    'cost_account' => '411002010901',
    'role_permissions' => [
        'libreria' => ['libreria.reportes.ventas', 'libreria.reportes.recibos'],
        'contador' => ['contaduria.reportes.ventas', 'contaduria.reportes.recibos'],
    ],
];
