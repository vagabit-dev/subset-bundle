<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Tests\Fixtures\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'user_accounts')]
class UserAccount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string')]
    public string $email;

    #[ORM\ManyToOne(targetEntity: Address::class)]
    #[ORM\JoinColumn(name: 'address_id', referencedColumnName: 'id', nullable: false)]
    public Address $address;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'manager_id', referencedColumnName: 'id', nullable: true)]
    public ?self $manager = null;

    /** @var Collection<int, UserGroup> */
    #[ORM\ManyToMany(targetEntity: UserGroup::class)]
    #[ORM\JoinTable(name: 'account_groups', joinColumns: [new ORM\JoinColumn(name: 'account_id', referencedColumnName: 'id')], inverseJoinColumns: [new ORM\JoinColumn(name: 'group_id', referencedColumnName: 'id')])]
    public Collection $groups;

    public function __construct(string $email, Address $address)
    {
        $this->email = $email;
        $this->address = $address;
        $this->groups = new ArrayCollection();
    }

    public function addGroup(UserGroup $group): void
    {
        if (!$this->groups->contains($group)) {
            $this->groups->add($group);
        }
        if (!$group->members->contains($this)) {
            $group->members->add($this);
        }
    }
}