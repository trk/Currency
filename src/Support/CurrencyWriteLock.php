<?php

declare(strict_types=1);

namespace Totoglu\Currency\Support;

use ProcessWire\Entries;

/**
 * Multi-dialect write lock and transaction coordinator for concurrent `Currency` mutations.
 */
final class CurrencyWriteLock
{
	public const string LOCK_PREFIX = 'pw_cur_write_';
	private const int LOCK_TIMEOUT_SECONDS = 5;

	/**
	 * @var array<string, bool>
	 */
	private static array $heldLocks = [];

	/**
	 * Execute `$callback` inside a dialect-appropriate advisory lock and database transaction.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function run(Entries $entries, callable $callback): mixed
	{
		$database = $entries->wire()->database;
		$dialect = strtolower(trim($database->dialect()->name()));
		$lockName = self::LOCK_PREFIX . substr(sha1((string) $entries->wire()->config->dbName), 0, 12);
		$reentrancyKey = spl_object_id($database) . ':' . $lockName;

		return self::executeForDialect(
			$dialect,
			$lockName,
			static fn(callable $inner): mixed => $entries->transaction($inner),
			static function (string $sql, array $params = []) use ($database): mixed {
				$stmt = $database->prepare($sql);
				foreach ($params as $param => $value) {
					$stmt->bindValue($param, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
				}
				$database->execute($stmt);
				$result = str_starts_with(strtoupper(ltrim($sql)), 'SELECT ') ? $stmt->fetchColumn() : null;
				$stmt->closeCursor();

				return $result;
			},
			$callback,
			$reentrancyKey,
			$database->inTransaction()
		);
	}

	/**
	 * Coordinate locking and transaction execution for a given SQL dialect (`mysql`, `pgsql`, `sqlite`, ...).
	 *
	 * @template T
	 * @param callable(callable(): T): T $transactionRunner
	 * @param callable(string, array<string, int|string>): mixed $sqlExecutor
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function executeForDialect(
		string $dialect,
		string $lockName,
		callable $transactionRunner,
		callable $sqlExecutor,
		callable $callback,
		?string $reentrancyKey = null,
		bool $inOuterTransaction = false,
	): mixed {
		if ($reentrancyKey !== null && isset(self::$heldLocks[$reentrancyKey])) {
			return $callback();
		}

		$normalizedDialect = strtolower(trim($dialect));

		if ($normalizedDialect === 'mysql') {
			if ($inOuterTransaction) {
				throw new \RuntimeException('Cannot acquire MySQL CurrencyWriteLock inside an uncommitted outer transaction.');
			}
			$acquired = false;
			try {
				$rawCol = $sqlExecutor('SELECT GET_LOCK(:lock_name, :timeout)', [
					':lock_name' => $lockName,
					':timeout' => self::LOCK_TIMEOUT_SECONDS,
				]);
				$acquired = $rawCol === 1 || $rawCol === '1';
			} catch (\Throwable $e) {
				throw new \RuntimeException('Failed to acquire Currency write lock: ' . $e->getMessage(), 0, $e);
			}

			if (!$acquired) {
				throw new \RuntimeException('Timed out waiting for Currency write lock.');
			}

			if ($reentrancyKey !== null) {
				self::$heldLocks[$reentrancyKey] = true;
			}
			try {
				return $transactionRunner($callback);
			} finally {
				if ($reentrancyKey !== null) {
					unset(self::$heldLocks[$reentrancyKey]);
				}
				try {
					$sqlExecutor('DO RELEASE_LOCK(:lock_name)', [
						':lock_name' => $lockName,
					]);
				} catch (\Throwable) {
				}
			}
		}

		if ($reentrancyKey !== null) {
			self::$heldLocks[$reentrancyKey] = true;
		}
		try {
			if ($normalizedDialect === 'pgsql') {
				return $transactionRunner(static function () use ($sqlExecutor, $lockName, $callback): mixed {
					$sqlExecutor('SELECT pg_advisory_xact_lock(hashtext(:lock_name))', [
						':lock_name' => $lockName,
					]);

					return $callback();
				});
			}

			return $transactionRunner($callback);
		} finally {
			if ($reentrancyKey !== null) {
				unset(self::$heldLocks[$reentrancyKey]);
			}
		}
	}
}
