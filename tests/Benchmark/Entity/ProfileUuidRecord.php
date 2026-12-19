<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuid;
use Vagabit\SubsetBundle\Tests\Benchmark\ProfileUuidType;

#[ORM\Entity]
#[ORM\Table(name: 'profile_uuid_records')]
final class ProfileUuidRecord
{
    #[ORM\Id]
    #[ORM\Column(type: ProfileUuidType::NAME, length: 36)]
    public ProfileUuid $id;

    #[ORM\Column(type: 'string')]
    public string $label;

    public function __construct(ProfileUuid $id, string $label)
    {
        $this->id = $id;
        $this->label = $label;
    }
}