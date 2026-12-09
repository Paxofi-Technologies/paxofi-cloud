<?php

declare(strict_types=1);

use Paxofi\Core\Configuration\Environment;

// The seller's details printed on invoice and credit note PDFs (payments
// threat model PD-4). Not secret. While name, address or TIN is empty, the
// PDF endpoints answer 503 invoice_pdf_unavailable rather than print an
// invoice without them. Address lines are separated by "|".
return static fn (Environment $env): array => [
    'seller' => [
        'name' => $env->get('INVOICE_SELLER_NAME', ''),
        'address' => $env->get('INVOICE_SELLER_ADDRESS', ''),
        'rc' => $env->get('INVOICE_SELLER_RC', ''),
        'tin' => $env->get('INVOICE_SELLER_TIN', ''),
        'vat' => $env->get('INVOICE_SELLER_VAT', ''),
        'email' => $env->get('INVOICE_SELLER_EMAIL', ''),
    ],
];
