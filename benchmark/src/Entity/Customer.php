<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customer')]
class Customer
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 180)]
    public string $email;

    #[ORM\Column(name: 'first_name', type: 'string', length: 80)]
    public string $firstName;

    #[ORM\Column(name: 'last_name', type: 'string', length: 80)]
    public string $lastName;

    #[ORM\Column(type: 'string', length: 30)]
    public string $phone;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: Address::class)]
    #[ORM\JoinColumn(name: 'address_id', referencedColumnName: 'id', nullable: false)]
    public Address $address;

    /** Nullable self-reference: gives the graph depth and, for a few customer pairs, cycles. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'referrer_id', referencedColumnName: 'id', nullable: true)]
    public ?Customer $referrer = null;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'customer_tag')]
    #[ORM\JoinColumn(name: 'customer_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'tag_id', referencedColumnName: 'id')]
    public Collection $tags;

    public function __construct()
    {
        $this->tags = new ArrayCollection();
    }
}
