<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Options\BaseOption;
use RoundlyConsulting\Options\Casts\EnumCast;
use RoundlyConsulting\Options\DataTransferObjects\OptionPayload;
use RoundlyConsulting\Options\Exceptions\InvalidOptionPayload;
use RoundlyConsulting\Options\Facades\Options;
use RoundlyConsulting\Options\Groups\OptionGroup;
use RoundlyConsulting\Options\Support\OptionStore;
use RoundlyConsulting\Options\Tests\Models\User;
use RoundlyConsulting\Options\Tests\Options\Priority;
use RoundlyConsulting\Options\Tests\Options\Status;
use RoundlyConsulting\Options\Tests\Options\ThemeOption;

/*
 * The contract fixtures the Rust twin (options-for-rust-laravel) copies byte-identical: the
 * SQLite schema, the owner scopes, the raw column form of every cast, PHP ciphertexts of
 * encrypted options, the export format, the import row rules and the presentation labels.
 * Run with OPTIONS_WRITE_CONTRACT=1 to rewrite them.
 */

function optionsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('OPTIONS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function optionsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/** An option with the given cast, for the cast vectors. */
function optionsContractOption(string $cast, bool $encrypted = false): BaseOption
{
    return new class($cast, $encrypted) extends BaseOption
    {
        public function __construct(private readonly string $cast, private readonly bool $secret)
        {
            parent::__construct(null);
        }

        public function key(): string
        {
            return 'contract';
        }

        public function castAs(): string|CastsAttributes
        {
            return $this->cast;
        }

        public function encrypted(): bool
        {
            return $this->secret;
        }
    };
}

/** A read-back value as JSON can hold it: dates as `Y-m-d H:i:s`, enums as their backing value. */
function optionsContractValue(mixed $value): mixed
{
    return match (true) {
        $value instanceof CarbonInterface => ['datetime' => $value->format('Y-m-d H:i:s')],
        $value instanceof BackedEnum => ['enum' => $value->value],
        $value instanceof Collection => ['collection' => $value->all()],
        default => $value,
    };
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $indexes = array_map(static fn (array $index): array => [
        'name' => $index['name'],
        'columns' => $index['columns'],
        'unique' => (bool) $index['unique'],
        'primary' => (bool) $index['primary'],
    ], Schema::getIndexes('options'));
    usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

    $tables = ['options' => [
        'columns' => array_map(static fn (array $column): array => [
            'name' => $column['name'],
            'type' => strtolower((string) $column['type']),
            'nullable' => (bool) $column['nullable'],
            'default' => $column['default'],
            'auto_increment' => (bool) $column['auto_increment'],
        ], Schema::getColumns('options')),
        'indexes' => $indexes,
        'foreign_keys' => [],
    ]];

    expect(Schema::getForeignKeys('options'))->toBe([]);

    optionsContract('schema.sqlite.json', optionsContractJson($tables));
});

it('matches the owner scope contract fixture', function (): void {
    $vectors = [];

    foreach ([[null, null], ['user', 1], ['user', 42], ['team1', 3], ['team', 13], ['App\\Models\\User', 7], ['team', 'abc'], ['team', '01J0000000000000000000000Z'], ['žltý', 5]] as [$type, $id]) {
        $vectors[] = [
            'owner_type' => $type,
            'owner_id' => $id,
            'scope' => OptionStore::scope($type, $id),
            'fingerprint' => OptionStore::fingerprint('theme', $type, $id),
        ];
    }

    optionsContract('scopes.json', optionsContractJson(['vectors' => $vectors]));
});

it('matches the casts contract fixture', function (): void {
    $writes = [
        ['string', 'hello'], ['string', ''], ['string', 'Žilina / ünïcode "quoted"'],
        ['integer', 0], ['integer', 42], ['integer', -7],
        ['float', 1.5], ['float', 1.0], ['float', -2.25], ['float', 0.1 + 0.2], ['float', 1e20], ['float', 1.0E-7], ['float', 123456789.125],
        ['boolean', true], ['boolean', false],
        ['array', ['a' => 1, 'b' => [true, null]]], ['array', [1, 2, 3]], ['array', []],
        ['array', ['url' => 'https://example.com/a/b', 'name' => 'Žilina', 'emoji' => '😀', 'float' => 1.0, 'half' => 0.5]],
        ['json', ['nested' => ['list' => ['x', 'y'], 'empty' => new stdClass]]],
        ['collection', collect(['dark', 'light'])],
        ['date', CarbonImmutable::parse('2026-03-04 15:16:17', 'UTC')], ['date', '2026-03-04'],
        ['datetime', CarbonImmutable::parse('2026-03-04 05:06:07', 'UTC')], ['datetime', CarbonImmutable::parse('2026-12-31 23:59:59.123456', 'UTC')],
        ['immutable_datetime', CarbonImmutable::parse('2027-01-02 03:04:05', 'UTC')],
        [EnumCast::class.':'.Status::class, Status::Active],
        [EnumCast::class.':'.Priority::class, Priority::High],
    ];

    $reads = [
        ['integer', '12abc'], ['integer', 'abc'], ['integer', '-3'], ['integer', '4.7'],
        ['float', '1e3'], ['float', 'abc'], ['float', '2.50'],
        ['boolean', '0'], ['boolean', ''], ['boolean', '1'], ['boolean', 'false'], ['boolean', 'yes'],
        ['array', 'not json'], ['array', 'null'], ['array', '{"a":"\\/x","b":"\\u017d"}'],
        ['date', '2026-03-04 15:16:17'], ['datetime', '2026-03-04 15:16:17'],
        [EnumCast::class.':'.Status::class, 'unknown'], [EnumCast::class.':'.Priority::class, '2'], [EnumCast::class.':'.Priority::class, 'x'],
        ['string', null],
    ];

    $name = static fn (string $cast): string => match ($cast) {
        EnumCast::class.':'.Status::class => 'enum:string',
        EnumCast::class.':'.Priority::class => 'enum:int',
        default => $cast,
    };

    optionsContract('casts.json', optionsContractJson([
        'enums' => ['enum:string' => ['active', 'inactive'], 'enum:int' => [1, 2]],
        'writes' => array_map(static function (array $vector) use ($name): array {
            $option = optionsContractOption($vector[0]);
            $raw = $option->serializeValue($vector[1]);

            return [
                'cast' => $name($vector[0]),
                'value' => optionsContractValue($vector[1]),
                'raw' => $raw,
                'read' => optionsContractValue($option->castStoredValue($raw)),
            ];
        }, $writes),
        'reads' => array_map(static fn (array $vector): array => [
            'cast' => $name($vector[0]),
            'raw' => $vector[1],
            'read' => optionsContractValue(optionsContractOption($vector[0])->castStoredValue($vector[1])),
        ], $reads),
    ]));
});

it('decrypts the encrypted contract fixture', function (): void {
    $path = __DIR__.'/../Fixtures/contract/encrypted.json';
    $key = 'base64:'.base64_encode(str_repeat("\x07", 32));

    $encrypter = new Encrypter(base64_decode(substr($key, 7)), 'AES-256-CBC');
    app()->instance('encrypter', $encrypter);
    Crypt::clearResolvedInstance('encrypter');

    $vectors = [['string', 'top secret'], ['integer', 42], ['boolean', true], ['array', ['token' => 'abc', 'n' => 1]], ['string', 'Žilina']];

    // Ciphertexts carry a random IV, so the fixture is written once and then only read back.
    if (getenv('OPTIONS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, optionsContractJson([
            'app_key' => $key,
            'cipher' => 'AES-256-CBC',
            'vectors' => array_map(static fn (array $vector): array => [
                'cast' => $vector[0],
                'value' => $vector[1],
                'raw' => optionsContractOption($vector[0], encrypted: true)->serializeValue($vector[1]),
            ], $vectors),
        ]));
    }

    /** @var array{app_key: string, vectors: list<array{cast: string, value: mixed, raw: string}>} $fixture */
    $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    expect($fixture['app_key'])->toBe($key)->and($fixture['vectors'])->toHaveCount(count($vectors));

    foreach ($fixture['vectors'] as $index => $vector) {
        expect($vector['cast'])->toBe($vectors[$index][0])
            ->and(optionsContractOption($vector['cast'], encrypted: true)->castStoredValue($vector['raw']))->toBe($vectors[$index][1]);
    }
});

it('matches the export contract fixture', function (): void {
    $previous = Relation::morphMap();
    Relation::morphMap(['user' => User::class]);

    try {
        $first = User::query()->create(['id' => 1]);
        $second = User::query()->create(['id' => 2]);

        Options::set(ThemeOption::class, 'dark');
        Options::set(ThemeOption::class, 'light', $first);
        Options::set(ThemeOption::class, null, $second);

        optionsContract('export.json', Options::exportJson()."\n");
    } finally {
        Relation::$morphMap = $previous;
    }
});

it('matches the import rows contract fixture', function (): void {
    $rows = [
        ['key' => 'theme', 'value' => 'dark'],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user', 'owner_id' => 5],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user', 'owner_id' => '5'],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user', 'owner_id' => '01J0000000000000000000000Z'],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user'],
        ['key' => 'theme', 'value' => 'dark', 'owner_id' => 5],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => '', 'owner_id' => ''],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user', 'owner_id' => -5],
        ['key' => 'theme', 'value' => 'dark', 'owner_type' => 'user', 'owner_id' => 5.5],
        ['key' => 'flag', 'value' => true],
        ['key' => 'flag', 'value' => false],
        ['key' => 'count', 'value' => 12],
        ['key' => 'ratio', 'value' => 0.25],
        ['key' => 'nothing', 'value' => null],
        ['key' => 'nothing'],
        ['key' => 'list', 'value' => [1, 2]],
        ['value' => 'x'],
        ['key' => 5, 'value' => 'x'],
    ];

    $vectors = array_map(static function (array $row): array {
        try {
            return ['row' => $row, 'payload' => OptionPayload::fromArray($row)->toArray()];
        } catch (InvalidOptionPayload $exception) {
            return ['row' => $row, 'error' => $exception->getMessage()];
        }
    }, $rows);

    optionsContract('import-rows.json', optionsContractJson(['vectors' => $vectors]));
});

it('matches the presentation contract fixture', function (): void {
    $keys = ['theme', 'ThemeOption', 'mail.from', 'dark_mode', 'darkMode', 'already spaced', 'HTMLParser', '2fa', 'x', 'billing-address', 'žltý kôň'];

    $groupLabel = static fn (string $key): string => (new class($key) extends OptionGroup
    {
        public function __construct(private readonly string $groupKey) {}

        public function key(): string
        {
            return $this->groupKey;
        }

        public function options(): array
        {
            return [];
        }
    })->label();

    optionsContract('presentation.json', optionsContractJson(['vectors' => array_map(static fn (string $key): array => [
        'key' => $key,
        'readable' => (new class($key) extends BaseOption
        {
            public function __construct(private readonly string $optionKey)
            {
                parent::__construct(null);
            }

            public function key(): string
            {
                return $this->optionKey;
            }
        })->readable(),
        'group_label' => $groupLabel($key),
    ], $keys)]));
});
