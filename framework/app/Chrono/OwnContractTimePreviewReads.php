<?php

namespace App\Chrono;

interface OwnContractTimePreviewReads
{
    public function ownContractTimePreview(?ContractPreviewInput $input, bool $useOpening = false): array;

    public function contractAccountPage(?int $target, int $historyPage): array;
}
