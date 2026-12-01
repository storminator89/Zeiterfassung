<?php

namespace App\Chrono;

interface OwnContractTimePreviewReads
{
    public function ownContractTimePreview(?ContractPreviewInput $input): array;
}
