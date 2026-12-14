<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_groups')]
class UserGroup
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $name;

    /** @var Collection<int, UserAccount> */
    #[ORM\ManyToMany(targetEntity: UserAccount::class, mappedBy: 'groups')]
    public Collection $members;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->members = new ArrayCollection();
    }
}