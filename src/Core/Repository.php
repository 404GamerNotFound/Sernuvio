<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDO;
use PDOStatement;

/** Gemeinsame Hilfsmethoden für alle Repositories. Immer Prepared Statements verwenden. */
abstract class Repository
{
    /** @param list<mixed> $params */
    protected function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /** @param list<mixed> $params */
    protected function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @param list<mixed> $params Liefert die Anzahl betroffener Zeilen. */
    protected function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** @param list<mixed> $params Liefert die ID der eingefügten Zeile. */
    protected function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Mehrere Schritte als Einheit.
     *
     * Gebraucht, wo zwei Zeilen nur zusammen Sinn ergeben — eine
     * Rechnungsnummer hochzählen und sie vergeben etwa. Verschachtelte
     * Aufrufe starten keine zweite Transaktion, sondern laufen in der
     * äußeren mit: PDO kann unter SQLite nicht schachteln.
     *
     * @template T
     * @param callable(): T $arbeit
     * @return T
     */
    protected function transaction(callable $arbeit): mixed
    {
        $pdo = Database::connection();
        if ($pdo->inTransaction()) {
            return $arbeit();
        }

        $pdo->beginTransaction();
        try {
            $ergebnis = $arbeit();
            $pdo->commit();

            return $ergebnis;
        } catch (\Throwable $fehler) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $fehler;
        }
    }

    /** @param list<mixed> $params */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = Database::connection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }
}
