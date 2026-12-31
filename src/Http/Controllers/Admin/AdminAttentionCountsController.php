<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Staff\AttentionCounts;
use PaxofiCloud\Http\Admin\AdminContext;

/** The counts beside menu pages (identity §6.39): numbers only, for the pages this member may act on. */
final readonly class AdminAttentionCountsController
{
    public function __construct(private AttentionCounts $counts)
    {
    }

    /** GET /admin-api/v1/attention-counts */
    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return AdminJson::ok($this->counts->forStaff($context->staffId()));
    }
}
