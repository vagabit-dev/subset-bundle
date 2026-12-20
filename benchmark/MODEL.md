# Benchmark model and scenario strategy

The benchmark schema is deliberately larger than a toy parent/child fixture, but it is not intended to imitate every application's schema. It gives the bundle repeatable coverage of common ORM graph shapes and a few expensive edge cases while keeping the main customer workload understandable. The model is generated deterministically for each scale and database engine.

## Core graph

The ordinary customer graph contains:

- `Customer` with an `Address`, a nullable self-reference, and two `Tag` links.
- `Address` to `Country`.
- `PurchaseOrder` rows owned by customers, with `OrderLine` rows referencing both an order and a `Product`.
- Three unmapped `audit_log` rows per customer, included through table selection.

This gives a typical subset both forward owning references and backward discovery: selecting customers discovers their orders and lines, while each line pulls in its product and each customer pulls in its address, country, referral chain, and tags. A few referral pairs form cycles so graph de-duplication and cycle handling are exercised. Core fan-outs use a fixed pseudo-random seed, so runs are repeatable rather than depending on a live dataset.

## Added shape variations

Three extra customer records are high-fan-out hubs. Their order counts are 2%, 1%, and 0.5% of the regular customers' combined order count; every hub order has 1–7 lines. The hubs use the last country so they do not change the existing country-1 discovery scenarios. A dedicated bestseller product appears as the first line item in every hub order, creating a shared high-degree target that the `hub_customer` and `hub_product` scenarios can measure from opposite directions.

Shipments are created for every tenth order, with one or two shipments per qualifying order and one to three events per shipment. `Shipment` has a scalar composite identifier `(purchaseOrderId, seq)`; a separate mapped `purchaseOrder` association (stored in `order_id`) links shipments back to orders for graph traversal. Each `ShipmentEvent` stores the same two shipment-key components, but maps its order component to a simple `PurchaseOrder` association rather than an ORM association to `Shipment`. This is a deliberate fallback because the bundle cannot currently query associations to composite-key entities. The model still exercises composite-key lookup and order-to-shipment/event discovery, while `composite_ids` selects 1,000 shipments directly by their composite identifiers.

The added hub, bestseller, shipment, and event rows are generated in a second deterministic pass. The original customer/order/product generation loop is left intact, so its random sequence is not perturbed. The scale names remain approximate: `ROWS_PER_CUSTOMER` is set to 35 to account for the added shipment graph and hub overhead, but actual row counts vary with seeded fan-outs. Hub customers sit after the regular customer ID range; regular percentage scenarios still select the first N regular customers.

## Why scenarios are separate

The base scenarios continue to focus on the regular graph, formats, anonymization, deletion, and import. `hub_customer` isolates the high-fan-out customer; `hub_product` exercises reverse discovery from a shared product; `composite_1pct` follows a regular customer subset through orders to shipments and events; and `composite_ids` exercises direct selection by composite IDs. Keeping these focused makes it easier to attribute a change in time, query count, or memory to a particular graph feature than a single all-inclusive “realistic” scenario would.

The existing customer-subset scenarios explicitly exclude shipments and shipment events from autodiscovery, preserving their original graph shape. The new schema changes total database size and the calculated customer count at each named scale, so compare published results only with their recorded schema/version and environment. The schema version is bumped to force already-seeded databases to be rebuilt.

## Scope and limits

This model covers integer IDs, a scalar composite ID, variable fan-out, a shared hub target, a self-cycle, many-to-many links, unmapped rows, and narrow-to-medium-width values. The association-valued composite ID and composite event-to-shipment association were intentionally avoided because the bundle's current DQL lookup path cannot query composite-key associations reliably; the extra `order_id` association column and scalar event key fields preserve useful graph traversal but are modeling compromises. The benchmark also has no inheritance hierarchy, UUID/string primary keys, embeddables, large JSON/blob payloads, or inverse-side many-to-many traversal. Its purpose is controlled performance comparison, not a universal prediction of application throughput.

See the [benchmark instructions](README.md) for seeding, running scenarios, and publishing results.