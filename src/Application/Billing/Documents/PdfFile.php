<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** A finished document and the file name it is sent under (PD-7). */
final readonly class PdfFile
{
    public function __construct(public string $filename, public string $bytes)
    {
        if (preg_match('/^(PXC|CN)-[0-9]{4}-[0-9]{6,}\.pdf$/D', $filename) !== 1) {
            throw new \InvalidArgumentException('Document file names are the document number.');
        }
    }
}
