<?php

declare(strict_types=1);

namespace Vagabit\SubsetBundle\Benchmark\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'shipment_event')]
class ShipmentEvent
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\ManyToOne(targetEntity: PurchaseOrder::class)]
    #[ORM\JoinColumn(name: 'shipment_purchase_order_id', referencedColumnName: 'id', nullable: false)]
    public PurchaseOrder $purchaseOrder;

    #[ORM\Column(name: 'shipment_seq', type: 'integer')]
    public int $shipmentSeq;

    #[ORM\Column(type: 'string', length: 20)]
    public string $status;

    #[ORM\Column(name: 'occurred_at', type: 'datetime_immutable')]
    public \DateTimeImmutable $occurredAt;
}