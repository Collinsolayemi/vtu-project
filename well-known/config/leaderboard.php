<?php
require_once __DIR__ . '/database.php';
require_once dirname(__DIR__) . '/lib/adildata/Leaderboard.php';

function adildata_leaderboard_options(array $input, ?DateTimeImmutable $now = null): array {
    return \Adildata\Leaderboard::options($input, $now);
}

function adildata_leaderboard($connection, array $user, array $input, bool $onlyMe = false): array {
    return \Adildata\Leaderboard::read($connection, $user, $input, $onlyMe);
}
