<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'shipment')]
class Shipment
{
    #[ORM\Id]
    #[ORM\Column(name: 'purchase_order_id', type: 'integer')]
    public int $purchaseOrderId;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $seq;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false)]
    public PurchaseOrder $purchaseOrder;

    #[ORM\Column(type: 'string', length: 32)]
    public string $carrier;

    #[ORM\Column(name: 'shipped_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $shippedAt;
}