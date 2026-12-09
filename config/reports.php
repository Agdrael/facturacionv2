<?php

return [
    'max_documents' => 10000,
    'max_days' => 366,
    'vat_account' => '21090101',
    'cost_account' => '411002010901',
    'detailed_account_prefixes' => ['1102', '110102', '110103'],
    'detailed_accounts' => ['2107010109', '2107010116', '210701011514'],
    'role_permissions' => [
        'libreria' => ['libreria.reportes.ventas', 'libreria.reportes.recibos'],
        'contador' => ['contaduria.reportes.ventas', 'contaduria.reportes.recibos'],
    ],
];
