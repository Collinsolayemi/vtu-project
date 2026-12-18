<?php

namespace Adildata;

interface BankTransferProvider
{
    public function banks(): array;
    public function resolve(string $bank, string $account): string;
    public function fee(int $amount): int;
    public function send(array $row): ?array;
    public function check(array $row): ?array;
}
