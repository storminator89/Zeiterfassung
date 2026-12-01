<?php

namespace App\Chrono;

interface OwnContractTimePreviewReads
{
    public function ownContractTimePreview(?ContractPreviewInput $input, bool $useOpening = false, ?string $accountMonth = null): array;

    public function contractAccountPage(?int $target, int $historyPage, int $ledgerPage = 1): array;
}
