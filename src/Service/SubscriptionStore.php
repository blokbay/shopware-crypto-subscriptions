<?php declare(strict_types=1);

namespace Blokbay\Subscriptions\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Table blokbay_subscription. Times are Unix timestamps (UTC) as in Schedule; ids are hex strings outside this class.
 */
class SubscriptionStore
{
    public const LIVE = ['active', 'suspended', 'pending-cancel'];
    private const BIN = ['id', 'sales_channel_id', 'language_id', 'currency_id', 'customer_id', 'product_id', 'renewal_order_id', 'parent_order_id', 'parent_line_item_id'];
    private const JSON = ['reminders', 'history'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): string
    {
        $id = Uuid::randomHex();
        $row = $this->encode($data + ['id' => $id, 'reminders' => [], 'history' => [], 'created_at' => self::now()]);
        $this->connection->insert('blokbay_subscription', $row);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): void
    {
        $this->connection->update('blokbay_subscription', $this->encode($data + ['updated_at' => self::now()]), ['id' => Uuid::fromHexToBytes($id)]);
    }

    /** @return array<string, mixed>|null */
    public function get(string $id): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT * FROM blokbay_subscription WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]);

        return $row === false ? null : $this->decode($row);
    }

    /** @return list<array<string, mixed>> */
    public function byParentOrder(string $orderId, string $status): array
    {
        return array_map($this->decode(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM blokbay_subscription WHERE parent_order_id = :o AND status = :s',
            ['o' => Uuid::fromHexToBytes($orderId), 's' => $status]
        ));
    }

    /** @return list<string> */
    public function liveIds(): array
    {
        return array_map(static fn ($v): string => strtolower(bin2hex((string) $v)), $this->connection->fetchFirstColumn(
            'SELECT id FROM blokbay_subscription WHERE status IN (:s) ORDER BY next_at',
            ['s' => self::LIVE],
            ['s' => \Doctrine\DBAL\ArrayParameterType::STRING]
        ));
    }

    /** @return list<array<string, mixed>> */
    public function forCustomer(string $customerId): array
    {
        return array_map($this->decode(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM blokbay_subscription WHERE customer_id = :c ORDER BY created_at DESC LIMIT 200',
            ['c' => Uuid::fromHexToBytes($customerId)]
        ));
    }

    /** @return array{rows: list<array<string, mixed>>, total: int} */
    public function page(int $page, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $page - 1) * $limit;
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM blokbay_subscription ORDER BY created_at DESC LIMIT ' . $limit . ' OFFSET ' . $offset);

        return ['rows' => array_map($this->decode(...), $rows), 'total' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM blokbay_subscription')];
    }

    /** Adds an entry to the history (kept to the latest 50). */
    public function log(string $id, string $event, array $extra = []): void
    {
        $sub = $this->get($id);
        if ($sub === null) {
            return;
        }
        $history = \is_array($sub['history']) ? $sub['history'] : [];
        $history[] = ['at' => time(), 'event' => $event] + $extra;
        $this->update($id, ['history' => \array_slice($history, -50)]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function encode(array $data): array
    {
        foreach ($data as $k => $v) {
            if (\in_array($k, self::BIN, true)) {
                $data[$k] = \is_string($v) && Uuid::isValid($v) ? Uuid::fromHexToBytes($v) : null;
            } elseif (\in_array($k, self::JSON, true)) {
                $data[$k] = (string) json_encode(\is_array($v) ? array_values($v) : []);
            } elseif (\is_bool($v)) {
                $data[$k] = (int) $v;
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        foreach (self::BIN as $k) {
            $row[$k] = isset($row[$k]) && \is_string($row[$k]) ? strtolower(bin2hex($row[$k])) : '';
        }
        foreach (self::JSON as $k) {
            $v = json_decode((string) ($row[$k] ?? '[]'), true);
            $row[$k] = \is_array($v) ? $v : [];
        }
        foreach (['quantity', 'length', 'payments', 'next_at', 'anchor', 'suspended_at', 'ended_at', 'started_at', 'renewal_due', 'number'] as $k) {
            $row[$k] = (int) ($row[$k] ?? 0);
        }
        // Names used by Schedule.
        $row['status'] = (string) $row['status'];
        $row['next'] = $row['next_at'];
        $row['renewal'] = $row['renewal_order_id'];
        $row['suspended'] = $row['suspended_at'];

        return $row;
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
