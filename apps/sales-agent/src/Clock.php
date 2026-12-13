<?php

declare(strict_types=1);

namespace SalesAgent;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
