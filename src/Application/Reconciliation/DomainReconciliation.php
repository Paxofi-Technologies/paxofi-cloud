<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Source;

/** Compares our domains with what the daily reads brought from each registrar (THREAT-MODEL-RECONCILIATION.md RC-5). It calls no registrar. */
final readonly class DomainReconciliation
{
    private const array NAMES = ['domainnameapi' => 'DomainNameAPI', 'go54' => 'go54 (Whogohost)', 'namecheap' => 'Namecheap', 'spaceship' => 'Spaceship'];
    private const int LIST_HOURS = 36;
    private const int READ_HOURS = 72;

    public function __construct(private OurDomains $domains, private NightlyRun $night, private Clock $clock)
    {
    }

    /** @return int registrars compared, 0 or 1 */
    public function runOnce(): int
    {
        if (!$this->night->looks(Area::Domains)) {
            return 0;
        }
        $registrars = [];
        $sources = [];
        foreach ($this->domains->registrars() as $row) {
            $source = new Source('registrar:' . $row['registrar'], Area::Domains, self::NAMES[$row['registrar']] ?? $row['registrar']);
            $registrars[$source->id] = $row;
            $sources[] = $source;
        }
        $source = $this->night->due(Area::Domains, $sources);
        if ($source === null) {
            return 0;
        }
        $row = $registrars[$source->id];
        $now = $this->clock->now();
        $read = $this->domains->read($row['registrar'], $now->modify('-' . self::READ_HOURS . ' hours'), $now);
        if ($row['has_list'] && ($row['list_completed_at'] === null || $row['list_completed_at'] < $now->modify('-' . self::LIST_HOURS . ' hours'))) {
            $this->night->failed($source, 'list_too_old');
        } elseif ($read['unread'] > 0 && $read['unread'] === $read['all']) {
            $this->night->failed($source, 'domains_not_read');
        } else {
            $this->night->completed($source, new Comparison($this->domains->differences($row['registrar'], $now), $read['all'], closesOthers: true, remark: $read['unread'] > 0 ? 'some_not_read' : ($row['has_list'] ? null : 'no_list')), $now);
        }

        return 1;
    }
}
