<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Catalogue;

/** The labels staff can put on a plan (THREAT-MODEL-HOSTING.md HO-98). A fixed list: customers never see typed text. */
enum PlanLabel: string
{
    case None = 'none';
    case Popular = 'popular';
    case Recommended = 'recommended';
    case BestValue = 'best_value';
    case New = 'new';
}
