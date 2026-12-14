<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\SystemParam;
use InvalidArgumentException;

/**
 * 系统参数注册表。
 *
 * 参数的类型、默认值与取值范围只在这里维护一份，数据库里只存 key/value 字符串；
 * 没有落库的参数回落到默认值，因此新增参数不需要数据迁移。
 */
final class SystemParams
{
    public const EXPIRY_WARNING_DAYS = 'expiry_warning_days';

    public const DEFAULT_PER_PAGE = 'default_per_page';

    public const STOCKTAKE_DEFAULT_BLIND = 'stocktake_default_blind';

    public const IMPORT_MAX_ROWS = 'import_max_rows';

    public const RESERVATION_EXPIRY_MINUTES = 'reservation_expiry_minutes';

    /**
     * @return array<string, array{label: string, description: string, type: string, default: int|bool, min?: int, max?: int}>
     */
    public static function definitions(): array
    {
        return [
            self::EXPIRY_WARNING_DAYS => [
                'label' => '效期预警提前天数',
                'description' => '批次到期日在今天加该天数之内时，库存余额与仪表盘提示临期',
                'type' => 'int',
                'default' => 30,
                'min' => 0,
                'max' => 3650,
            ],
            self::DEFAULT_PER_PAGE => [
                'label' => '列表默认每页条数',
                'description' => '分页列表未显式传 per_page 时使用的条数',
                'type' => 'int',
                'default' => 20,
                'min' => 5,
                'max' => 100,
            ],
            self::STOCKTAKE_DEFAULT_BLIND => [
                'label' => '盘点默认盲盘',
                'description' => '新建盘点单时盲盘开关的默认值',
                'type' => 'bool',
                'default' => false,
            ],
            self::IMPORT_MAX_ROWS => [
                'label' => '导入单次最大行数',
                'description' => '商品、库位与期初库存导入单次允许的最大行数',
                'type' => 'int',
                'default' => 1000,
                'min' => 1,
                'max' => 10000,
            ],
            self::RESERVATION_EXPIRY_MINUTES => [
                'label' => '库存预占有效分钟数',
                'description' => '出库单库存预占自动过期释放的分钟数',
                'type' => 'int',
                'default' => 30,
                'min' => 1,
                'max' => 1440,
            ],
        ];
    }

    public static function isValidKey(string $key): bool
    {
        return array_key_exists($key, self::definitions());
    }

    /**
     * 读取参数；未落库时回落到默认值。
     */
    public static function get(string $key): int|bool
    {
        $definition = self::definition($key);
        $stored = SystemParam::query()->where('key', $key)->value('value');

        if ($stored === null) {
            return $definition['default'];
        }

        return $definition['type'] === 'bool'
            ? filter_var($stored, FILTER_VALIDATE_BOOLEAN)
            : (int) $stored;
    }

    /**
     * 读取全部参数的当前值。
     *
     * @return array<string, int|bool>
     */
    public static function all(): array
    {
        $values = [];

        foreach (array_keys(self::definitions()) as $key) {
            $values[$key] = self::get($key);
        }

        return $values;
    }

    /**
     * 供接口展示：定义与当前值一起返回。
     *
     * @return list<array<string, mixed>>
     */
    public static function describe(): array
    {
        $rows = [];

        foreach (self::definitions() as $key => $definition) {
            $rows[] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'type' => $definition['type'],
                'value' => self::get($key),
                'default' => $definition['default'],
                'min' => $definition['min'] ?? null,
                'max' => $definition['max'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * 写入参数并返回落库记录。
     *
     * @throws BusinessRuleException 参数名未知或取值越界
     */
    public static function set(string $key, mixed $value): SystemParam
    {
        $definition = self::definition($key);

        if ($definition['type'] === 'bool') {
            if (! is_bool($value) && ! in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
                throw new BusinessRuleException('参数取值无效', ['value' => ['只能取 true 或 false']]);
            }

            $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        } else {
            if (! is_numeric($value) || (int) $value != $value) {
                throw new BusinessRuleException('参数取值无效', ['value' => ['必须是整数']]);
            }

            $int = (int) $value;
            $min = $definition['min'] ?? null;
            $max = $definition['max'] ?? null;

            if (($min !== null && $int < $min) || ($max !== null && $int > $max)) {
                throw new BusinessRuleException('参数取值超出范围', [
                    'value' => [sprintf('允许范围 %s ~ %s', $min ?? '-∞', $max ?? '+∞')],
                ]);
            }

            $normalized = (string) $int;
        }

        return SystemParam::query()->updateOrCreate(['key' => $key], ['value' => $normalized]);
    }

    /**
     * @return array{label: string, description: string, type: string, default: int|bool, min?: int, max?: int}
     */
    private static function definition(string $key): array
    {
        $definitions = self::definitions();

        if (! isset($definitions[$key])) {
            throw new InvalidArgumentException("未知的系统参数：{$key}");
        }

        return $definitions[$key];
    }
}
