<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Currency\Tests\Unit;

use ProcessWire\Permission;
use ProcessWire\React;
use ProcessWire\Role;
use ProcessWire\User;
use ProcessWire\Currency;
use ProcessWire\Entries;
use Totoglu\Currency\Storage\CurrencyBlueprints;
use Totoglu\Currency\Support\CurrencyAccess;
use Totoglu\Entries\Entity\EntryItem;
use function ProcessWire\bootCurrencyForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

test('Currency lazily registers currency command search provider with view RBAC, ?id= edit routes, caps, and selector safety', function (): void {
	$currency = bootCurrencyForTesting();
	expect($currency)->toBeInstanceOf(Currency::class);

	$react = wire('react') instanceof React ? wire('react') : React::instance();
	$registry = $react->commandSearch();

	expect($registry->has('currency'))->toBeTrue();

	$entries = Entries::instance();
	expect($entries)->toBeInstanceOf(Entries::class);
	CurrencyBlueprints::register($entries);

	$token = 'curcmd' . bin2hex(random_bytes(4));
	$createdEntryIds = [];
	$users = wire('users');
	$roles = wire('roles');
	$permissions = wire('permissions');
	$prevUser = $users->getCurrentUser();
	$superUser = $users->get('roles=superuser');
	expect($superUser instanceof User && $superUser->id > 0)->toBeTrue();

	$createdPerm = false;
	$perm = null;
	$roleWithPerm = null;
	$roleWithoutPerm = null;
	$userWithPerm = null;
	$userWithoutPerm = null;

	try {
		$users->setCurrentUser($superUser);
		$perm = $permissions->get(CurrencyAccess::PERMISSION_VIEW);
		if (!$perm instanceof Permission || !$perm->id) {
			$perm = $permissions->add(CurrencyAccess::PERMISSION_VIEW);
			$createdPerm = true;
		}

		$roleWithPerm = $roles->add('currency-cmd-ok-' . $token);
		$roleWithPerm->addPermission($perm);
		$roles->save($roleWithPerm);

		$roleWithoutPerm = $roles->add('currency-cmd-no-' . $token);
		$roles->save($roleWithoutPerm);

		$userWithPerm = $users->add('currency-u-ok-' . $token);
		$userWithPerm->addRole('guest');
		$userWithPerm->addRole($roleWithPerm);
		$userWithPerm->pass = bin2hex(random_bytes(8));
		$users->save($userWithPerm);

		$userWithoutPerm = $users->add('currency-u-no-' . $token);
		$userWithoutPerm->addRole('guest');
		$userWithoutPerm->addRole($roleWithoutPerm);
		$userWithoutPerm->pass = bin2hex(random_bytes(8));
		$users->save($userWithoutPerm);

		$codes = ['QZA', 'QZB', 'QZC', 'QZD', 'QZE', 'QZF'];
		$primaryCurrencyId = '';
		foreach ($codes as $idx => $code) {
			$existing = $entries->findOne('type=' . CurrencyBlueprints::TYPE_CURRENCIES . ", code={$code}, include=all");
			if ($existing instanceof EntryItem && !$existing->isNull()) {
				$entries->delete($existing->id, true);
			}
			$item = $entries->create(CurrencyBlueprints::TYPE_CURRENCIES, [
				'code' => $code,
				'title' => $idx === 1 ? "Test Unit & Co {$token}" : "Test Unit {$idx} {$token}",
				'symbol' => $code,
				'minor_units' => 2,
				'exchange_rate' => '1.25000000',
				'sort_order' => 900 + $idx,
			]);
			$item->status = EntryItem::STATUS_PUBLISHED;
			$entries->save($item);
			$createdEntryIds[] = $item->id;
			if ($idx === 0) {
				$primaryCurrencyId = $item->id;
			}
		}

		// RBAC: Guest denied
		$guest = $users->getGuestUser();
		$users->setCurrentUser($guest);
		$guestHits = array_values(array_filter(
			$registry->search($token, $guest, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'currency-item-')
		));
		expect($guestHits)->toBe([]);

		// RBAC: Unprivileged user denied
		$users->setCurrentUser($userWithoutPerm);
		$unprivHits = array_values(array_filter(
			$registry->search($token, $userWithoutPerm, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'currency-item-')
		));
		expect($unprivHits)->toBe([]);

		// RBAC: View-permitted user allowed; verify ?id= route (no ?type= param) & cap of 5
		$users->setCurrentUser($userWithPerm);
		$results = array_values(array_filter(
			$registry->search($token, $userWithPerm, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'currency-item-')
		));
		expect(count($results))->toBe(5);

		$expectedBase = rtrim($currency->adminUrl(), '/') . '/';
		$byId = [];
		foreach ($results as $row) {
			$byId[(string) $row['id']] = $row;
			expect(str_starts_with((string) $row['href'], $expectedBase . 'edit/?id='))->toBeTrue()
				->and((string) $row['href'])->not->toContain('type=')
				->and((string) $row['href'])->not->toStartWith('//')
				->and($row['icon'])->toBe('coins')
				->and($row['isInertia'])->toBeTrue();
		}

		expect($byId['currency-item-' . $primaryCurrencyId]['label'] ?? '')->toBe("QZA — Test Unit 0 {$token}")
			->and($byId['currency-item-' . $primaryCurrencyId]['href'] ?? '')->toBe(
				$expectedBase . 'edit/?id=' . rawurlencode($primaryCurrencyId)
			);

		$decodedHit = array_values(array_filter(
			$results,
			static fn(array $item): bool => str_starts_with((string) ($item['label'] ?? ''), 'QZB — ')
		));
		expect($decodedHit[0]['label'] ?? '')->toBe("QZB — Test Unit & Co {$token}");

		// Per-provider limit < 5
		$limited = array_values(array_filter(
			$registry->search($token, $userWithPerm, 16, 2),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'currency-item-')
		));
		expect(count($limited))->toBeLessThanOrEqual(2);

		// Selector injection safety
		$users->setCurrentUser($superUser);
		$injected = array_values(array_filter(
			$registry->search($token . '", id>0, (code!=', $superUser, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'currency-item-')
		));
		expect($injected)->toBe([]);
	} finally {
		try {
			if ($superUser instanceof User && $superUser->id > 0) {
				$users->setCurrentUser($superUser);
			}
		} catch (\Throwable) {
		}
		foreach ($createdEntryIds as $id) {
			try {
				$entries->delete($id);
			} catch (\Throwable) {
			}
		}
		if ($userWithPerm instanceof User && $userWithPerm->id) {
			try {
				$users->delete($userWithPerm);
			} catch (\Throwable) {
			}
		}
		if ($userWithoutPerm instanceof User && $userWithoutPerm->id) {
			try {
				$users->delete($userWithoutPerm);
			} catch (\Throwable) {
			}
		}
		if ($roleWithPerm instanceof Role && $roleWithPerm->id) {
			try {
				$roles->delete($roleWithPerm);
			} catch (\Throwable) {
			}
		}
		if ($roleWithoutPerm instanceof Role && $roleWithoutPerm->id) {
			try {
				$roles->delete($roleWithoutPerm);
			} catch (\Throwable) {
			}
		}
		if ($createdPerm && $perm instanceof Permission && $perm->id) {
			try {
				$permissions->delete($perm);
			} catch (\Throwable) {
			}
		}
		try {
			$users->setCurrentUser($prevUser);
		} catch (\Throwable) {
		}
	}
});
