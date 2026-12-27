<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\StaffNoticeStore;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Application\Notifications\StaffNotices;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestId;

/**
 * The staff bell (THREAT-MODEL-NOTIFICATIONS.md NB-5, NB-9): the signed-in
 * member's own notices, and of those only the kinds their roles allow now.
 */
final readonly class AdminNotificationsController
{
    public function __construct(private StaffNoticeStore $notices, private Clock $clock)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($context);
    }

    public function read(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $id = $data['id'] ?? null;
        $older = $data['older'] ?? false;
        if ($data === null || array_diff_key($data, ['id' => 1, 'older' => 1]) !== [] || !is_string($id) || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || !is_bool($older)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        if (!$this->notices->read($context->staffId(), self::kinds($context), $id, $older, $this->clock->now())) {
            return ProblemDetails::response(404, 'notification_not_found', RequestId::of($request));
        }

        return $this->answer($context);
    }

    private function answer(AdminContext $context): HttpResponse
    {
        $since = $this->clock->now()->modify('-' . EmailRetention::SENT_DAYS . ' days');
        $kinds = self::kinds($context);

        return AdminJson::ok([
            'notifications' => array_map(static fn (array $n): array => [
                'id' => $n['id'],
                'area' => StaffNotices::PAGES[$n['kind']] ?? 'overview',
                'title' => $n['title'],
                'created_at' => $n['created_at']->format('Y-m-d\TH:i:s\Z'),
                'read' => $n['read'],
            ], $this->notices->recent($context->staffId(), $kinds, $since)),
            'unread' => $this->notices->unread($context->staffId(), $kinds, $since),
        ]);
    }

    /** @return list<string> */
    private static function kinds(AdminContext $context): array
    {
        return $context->principal === null ? [] : StaffNotices::kindsFor($context->principal);
    }
}
