<?php
namespace axenox\ETL\Interfaces;

interface ResponseValidationConfigInterface
{
    public function isResponseValidationEnabled(): bool;

    public function getMaxResponseValidationBytes(): ?int;
}
