<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PDO;
use Station0\Service\DocumentIndex;

/**
 * Notes every prepared statement an index runs: `RecordedStatement::on($index)`
 * returns the list it fills with [sql, params].
 */
final class RecordedStatement extends \PDOStatement
{
    protected function __construct(private readonly \ArrayObject $log)
    {
    }

    /** @return \ArrayObject<int, array{0: string, 1: list<mixed>}> */
    public static function on(DocumentIndex $index): \ArrayObject
    {
        $index->sync(); // its own statements are not of interest
        $log = new \ArrayObject();
        $db  = (new \ReflectionProperty(DocumentIndex::class, 'db'))->getValue($index);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class, [$log]]);
        return $log;
    }

    public function execute(?array $params = null): bool
    {
        $this->log->append([$this->queryString, $params ?? []]);
        return parent::execute($params);
    }

    /**
     * The documents marks were made for; null when a statement made them for
     * whatever it matched.
     *
     * @param \ArrayObject<int, array{0: string, 1: list<mixed>}> $log
     * @return list<string>|null
     */
    public static function marked(\ArrayObject $log): ?array
    {
        $keys = [];
        foreach ($log as [$sql, $params]) {
            if (!preg_match('/\b(highlight|snippet)\s*\(/', $sql)) {
                continue;
            }
            if (!str_contains($sql, 'd.key IN (')) {
                return null;
            }
            array_push($keys, ...array_slice($params, 1)); // the first is the MATCH
        }
        return $keys;
    }
}
