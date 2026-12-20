<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'address')]
class Address
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 255)]
    public string $street;

    #[ORM\Column(type: 'string', length: 100)]
    public string $city;

    #[ORM\Column(name: 'postal_code', type: 'string', length: 20)]
    public string $postalCode;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'country_id', referencedColumnName: 'id', nullable: false)]
    public Country $country;
}
