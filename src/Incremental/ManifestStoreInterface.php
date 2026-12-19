<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Incremental;

interface ManifestStoreInterface
{
    public function load(string $dump): ?Manifest;

    public function save(Manifest $manifest): void;
}