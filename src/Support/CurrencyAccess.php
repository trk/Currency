<?php

declare(strict_types=1);

namespace Totoglu\Currency\Support;

use ProcessWire\ProcessWire;
use ProcessWire\User;
use ProcessWire\WirePermissionException;

/**
 * 3-tier RBAC access guard for `Currency` (`currency-admin`, `currency-manage`, `currency-view`).
 */
final class CurrencyAccess
{
	public const string PERMISSION_ADMIN = 'currency-admin';
	public const string PERMISSION_MANAGE = 'currency-manage';
	public const string PERMISSION_VIEW = 'currency-view';

	/**
	 * @return list<string>
	 */
	public static function allPermissions(): array
	{
		return [
			self::PERMISSION_ADMIN,
			self::PERMISSION_MANAGE,
			self::PERMISSION_VIEW,
		];
	}

	public static function canView(?User $user = null): bool
	{
		return self::hasAnyPermission($user, [
			self::PERMISSION_ADMIN,
			self::PERMISSION_MANAGE,
			self::PERMISSION_VIEW,
		]);
	}

	public static function canManage(?User $user = null): bool
	{
		return self::hasAnyPermission($user, [
			self::PERMISSION_ADMIN,
			self::PERMISSION_MANAGE,
		]);
	}

	public static function canAdmin(?User $user = null): bool
	{
		return self::hasAnyPermission($user, [
			self::PERMISSION_ADMIN,
		]);
	}

	/**
	 * @param list<string> $permissions
	 */
	private static function hasAnyPermission(?User $user, array $permissions): bool
	{
		$u = self::resolveUser($user);
		if (!$u instanceof User || !$u->isLoggedin() || $u->isGuest()) {
			return false;
		}
		if ($u->isSuperuser()) {
			return true;
		}

		foreach ($permissions as $permission) {
			if (self::hasSafePermission($u, $permission)) {
				return true;
			}
		}

		return false;
	}

	public static function assertView(?User $user = null): void
	{
		if (!self::canView($user)) {
			throw new WirePermissionException('Currency view permission required.');
		}
	}

	public static function assertManage(?User $user = null): void
	{
		if (!self::canManage($user)) {
			throw new WirePermissionException('Currency management permission required.');
		}
	}

	public static function assertAdmin(?User $user = null): void
	{
		if (!self::canAdmin($user)) {
			throw new WirePermissionException('Currency administrator permission required.');
		}
	}

	/**
	 * Guard against numeric-string RBAC IDs and malformed permission names.
	 */
	public static function hasSafePermission(User $user, string $permission): bool
	{
		$clean = trim($permission);
		if ($clean === '' || ctype_digit($clean) || preg_match('/^[a-zA-Z0-9_-]+$/', $clean) !== 1) {
			return false;
		}

		return (bool) $user->hasPermission($clean);
	}

	private static function resolveUser(?User $user): ?User
	{
		if ($user instanceof User) {
			return $user;
		}
		$pw = ProcessWire::getCurrentInstance();

		return $pw !== null ? $pw->user : null;
	}
}
