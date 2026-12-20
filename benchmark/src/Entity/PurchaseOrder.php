<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'purchase_order')]
#[ORM\Index(name: 'idx_purchase_order_status', columns: ['status'])]
class PurchaseOrder
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 32)]
    public string $number;

    #[ORM\Column(type: 'string', length: 20)]
    public string $status;

    #[ORM\Column(name: 'placed_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $placedAt;

    #[ORM\Column(type: 'decimal', precision: 12, scale: 2)]
    public string $total;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'customer_id', referencedColumnName: 'id', nullable: false)]
    public Customer $customer;
}
