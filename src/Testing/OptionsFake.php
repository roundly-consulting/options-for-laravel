<?php

declare(strict_types=1);

namespace RoundlyConsulting\Options\Testing;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert;
use RoundlyConsulting\Options\BaseOption;
use RoundlyConsulting\Options\DataTransferObjects\OptionPayload;
use RoundlyConsulting\Options\Enums\OptionChangeType;
use RoundlyConsulting\Options\OptionInterface;
use RoundlyConsulting\Options\OptionsManager;
use RoundlyConsulting\Options\Support\OptionAuthorizer;
use RoundlyConsulting\Options\Support\OptionObservers;

/**
 * `Options::fake()`: an in-memory options store that never touches the database.
 * Every write — the facade, an injected manager, `for()` / `option()` / `key()` /
 * `group()` handles, an option instance (`ThemeOption::for($user)->set()`) and
 * the `HasOptions` trait — lands here, is recorded and fires the registered
 * observers. Writes are validated and stored in their raw column form, so reads
 * return the cast type the real manager would and a write it would reject fails
 * here too. Authorization still applies; events and caches do not.
 */
final class OptionsFake extends OptionsManager
{
    /**
     * Stored values per scope (`global` or `morphClass:key`), keyed by option
     * key: the raw column string, as the database would hold it.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $store = [];

    /**
     * Each scope's keys in the order of their first write. A forgotten key keeps its
     * place, so a later write revives it there, as a soft-deleted row keeps its id
     * in the real manager's listings.
     *
     * @var array<string, list<string>>
     */
    private array $order = [];

    /**
     * The owner type and id behind each non-global scope, for export().
     *
     * @var array<string, array{0: string, 1: int|string}>
     */
    private array $owners = [];

    /**
     * @var list<array{key: string, value: mixed, owner: ?Model}>
     */
    private array $sets = [];

    /**
     * @var list<array{key: string, owner: ?Model}>
     */
    private array $forgotten = [];

    /**
     * @var list<list<OptionPayload>>
     */
    private array $imports = [];

    /**
     * A fake that keeps the keys registered on the manager it replaces — a
     * provider's `Options::register()` ran before the test installed it.
     */
    public static function replacing(OptionsManager $manager): self
    {
        $fake = app(self::class);
        $fake->register($manager->registered());

        return $fake;
    }

    public function get(string $option, ?Model $owner = null): mixed
    {
        $instance = $this->resolve($option, $owner);
        $this->guardRead($instance, $owner);
        $key = $instance->key();

        if (! array_key_exists($key, $this->store[$this->scope($owner)] ?? [])) {
            return $instance->default();
        }

        $stored = $this->store[$this->scope($owner)][$key];

        // A plain OptionInterface's value is kept as given; only a column string is cast.
        return $instance instanceof BaseOption && (is_string($stored) || $stored === null)
            ? $instance->castStoredValue($stored)
            : $stored;
    }

    public function set(string $option, mixed $value, ?Model $owner = null): void
    {
        $instance = $this->resolve($option, $owner);
        $this->guardWrite($instance, $owner);

        [$stored, $cast] = [$value, $value];

        if ($instance instanceof BaseOption) {
            $instance->validateValue($value);
            $stored = $instance->serializeValue($value);
            $cast = $instance->castStoredValue($stored);
        }

        $this->put($instance->key(), $stored, $owner?->getMorphClass(), $owner?->getKey());
        $this->sets[] = ['key' => $instance->key(), 'value' => $value, 'owner' => $owner];

        app(OptionObservers::class)->dispatch($instance->key(), OptionChangeType::Set, $cast, $owner);
    }

    public function has(string $option, ?Model $owner = null): bool
    {
        // resolveOption(): a plain OptionInterface keeps its own storage, so the
        // real manager refuses has()/forget() for it — and so does the fake.
        $instance = $this->resolveOption($option, $owner);
        $this->guardRead($instance, $owner);

        return array_key_exists($instance->key(), $this->store[$this->scope($owner)] ?? []);
    }

    public function forget(string $option, ?Model $owner = null): void
    {
        $instance = $this->resolveOption($option, $owner);
        $this->guardWrite($instance, $owner);

        unset($this->store[$this->scope($owner)][$instance->key()]);
        $this->forgotten[] = ['key' => $instance->key(), 'owner' => $owner];

        app(OptionObservers::class)->dispatch($instance->key(), OptionChangeType::Forgotten, null, $owner);
    }

    /**
     * @return Collection<string, mixed>
     */
    public function all(?Model $owner = null): Collection
    {
        return $this->onlyReadable(collect($this->ordered($this->scope($owner))), $owner);
    }

    /**
     * The in-memory values as payloads, with the real export's scoping and
     * authorization rules.
     *
     * @return list<OptionPayload>
     */
    public function export(?Model $owner = null, bool $globalOnly = false): array
    {
        $payloads = [];

        foreach (array_keys($this->store) as $scope) {
            if ($owner !== null ? $scope !== $this->scope($owner) : ($globalOnly && $scope !== 'global')) {
                continue;
            }

            [$ownerType, $ownerId] = $this->owners[$scope] ?? [null, null];

            foreach ($this->ordered($scope) as $key => $value) {
                $payloads[] = new OptionPayload($key, $value, $ownerType, $ownerId);
            }
        }

        return app(OptionAuthorizer::class)->readablePayloads($payloads);
    }

    /**
     * Authorize, record and load the payloads into the in-memory store.
     *
     * @param  array<mixed>|string  $payload
     */
    public function import(array|string $payload): int
    {
        $payloads = $this->payloads($payload);

        app(OptionAuthorizer::class)->authorizeImport($payloads);

        foreach ($payloads as $row) {
            $this->put($row->key, $row->value, $row->ownerType, $row->ownerId);
        }

        $this->imports[] = $payloads;

        return count($payloads);
    }

    /**
     * `remember()`'s write: only if nothing is stored by now, as the real manager does.
     */
    protected function setIfAbsent(string $option, mixed $value, ?Model $owner = null): void
    {
        if (! $this->has($option, $owner)) {
            $this->set($option, $value, $owner);
        }
    }

    /**
     * No database, so no transaction: the batch was already checked up front.
     *
     * @param  list<OptionInterface>  $options
     * @param  Closure(): void  $writes
     */
    protected function atomically(array $options, Closure $writes): void
    {
        $writes();
    }

    public function flushCache(): void
    {
        // No persistent cache in the fake; nothing to flush.
    }

    public function assertSet(string $option, mixed $value = null, ?Model $owner = null): void
    {
        $key = $this->resolve($option, $owner)->key();

        $matched = collect($this->sets)->contains(fn (array $record): bool => $record['key'] === $key
            && $this->ownersMatch($record['owner'], $owner)
            && ($value === null || $record['value'] === $value));

        Assert::assertTrue($matched, "Failed asserting that option [{$key}] was set.");
    }

    public function assertNothingSet(): void
    {
        Assert::assertSame([], $this->sets, 'Failed asserting that no options were set.');
    }

    public function assertForgotten(string $option, ?Model $owner = null): void
    {
        $key = $this->resolve($option, $owner)->key();

        $matched = collect($this->forgotten)->contains(
            fn (array $record): bool => $record['key'] === $key && $this->ownersMatch($record['owner'], $owner),
        );

        Assert::assertTrue($matched, "Failed asserting that option [{$key}] was forgotten.");
    }

    public function assertNothingForgotten(): void
    {
        Assert::assertSame([], $this->forgotten, 'Failed asserting that no options were forgotten.');
    }

    /**
     * @param  (Closure(list<OptionPayload>): bool)|null  $callback
     */
    public function assertImported(?Closure $callback = null): void
    {
        $matched = array_filter($this->imports, static fn (array $payloads): bool => $callback === null || $callback($payloads) === true);

        Assert::assertNotEmpty($matched, 'Failed asserting that options were imported.');
    }

    public function assertNothingImported(): void
    {
        Assert::assertSame([], $this->imports, 'Failed asserting that no options were imported.');
    }

    private function put(string $key, mixed $value, ?string $ownerType, int|string|null $ownerId): void
    {
        $scope = $ownerType === null || $ownerId === null ? 'global' : $ownerType.':'.$ownerId;

        if ($scope !== 'global') {
            $this->owners[$scope] = [$ownerType, $ownerId];
        }

        $this->store[$scope][$key] = $value;

        if (! in_array($key, $this->order[$scope] ?? [], true)) {
            $this->order[$scope][] = $key;
        }
    }

    /**
     * A scope's stored values in first-write order.
     *
     * @return array<string, mixed>
     */
    private function ordered(string $scope): array
    {
        $values = [];

        foreach ($this->order[$scope] ?? [] as $key) {
            if (array_key_exists($key, $this->store[$scope] ?? [])) {
                $values[$key] = $this->store[$scope][$key];
            }
        }

        return $values;
    }

    private function guardRead(mixed $instance, ?Model $owner): void
    {
        if ($instance instanceof BaseOption) {
            app(OptionAuthorizer::class)->read($instance, $owner);
        }
    }

    private function guardWrite(mixed $instance, ?Model $owner): void
    {
        if ($instance instanceof BaseOption) {
            app(OptionAuthorizer::class)->write($instance, $owner);
        }
    }

    private function ownersMatch(?Model $a, ?Model $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->getMorphClass() === $b->getMorphClass()
            && $a->getKey() === $b->getKey();
    }

    private function scope(?Model $owner): string
    {
        if ($owner === null) {
            return 'global';
        }

        return $owner->getMorphClass().':'.$owner->getKey();
    }
}
