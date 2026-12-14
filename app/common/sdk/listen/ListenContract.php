<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\constant\ApiResponseConstant;
use app\exception\BusinessException;

/**
 * 增强插件与内嵌插件之间的配置契约：识别与通知依赖这些字段名，改名即视为不兼容。
 * 只在通道实际被使用时核对，插件发现和后台列表不受影响。
 */
final class ListenContract
{
    /** 识别、通知密钥与收款码展示共同依赖的字段；内嵌插件缺少任一项时拒绝启用本通道。 */
    public const REQUIRED_FIELDS = [
        'receipt_match_mode',
        'receipt_valid_seconds',
        'amount_offset_max',
        'receipt_qrcode_content',
        'sms_forwarder_secret',
        'sms_forwarder_time_tolerance',
    ];

    /**
     * @param list<array<string,mixed>> $schema 内嵌插件的配置字段定义
     * @throws BusinessException 内嵌插件字段改名或被移除，避免用空值静默收发通知
     */
    public static function assertSchema(string $plugin, array $schema): void
    {
        $fields = [];
        foreach ($schema as $field) {
            if (is_array($field) && is_string($field['field'] ?? null)) {
                $fields[$field['field']] = true;
            }
        }
        $missing = array_values(array_diff(self::REQUIRED_FIELDS, array_keys($fields)));
        if ($missing !== []) {
            throw new BusinessException(
                '监听增强插件与「' .
                    $plugin .
                    '」的配置字段不一致，缺少：' .
                    implode('、', $missing) .
                    '。请按当前上游版本适配本插件后再启用该通道',
                ApiResponseConstant::SERVICE_UNAVAILABLE,
            );
        }
    }
}
