<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

/**
 * 未识别消息的可诊断指纹：只保留来源、标题骨架、字段名和正文骨架。
 * 数字一律替换为 #，不保存金额、备注或完整正文，避免未匹配流水进入业务日志。
 */
final class ListenFingerprint
{
    private const MAX_BYTES = 360;

    /**
     * @param list<string> $keys 明细字段名
     */
    public static function describe(
        string $source,
        ?string $title = null,
        array $keys = [],
        ?string $text = null,
    ): string {
        $parts = ['来源=' . self::skeleton($source, 32)];
        if ($title !== null && $title !== '') {
            $parts[] = '标题=' . self::skeleton($title, 64);
        }
        if ($keys !== []) {
            $parts[] = '字段=' . self::skeleton(implode('/', $keys), 96);
        }
        if ($text !== null && $text !== '') {
            $parts[] = '正文=' . self::skeleton($text, 120);
        }
        return mb_strcut(implode(' ', $parts), 0, self::MAX_BYTES, 'UTF-8');
    }

    /** 连续数字合成一个 #，压掉空白与换行，只留可用作模板比对的骨架。 */
    private static function skeleton(string $value, int $limit): string
    {
        $value = (string) preg_replace('/[0-9]+/u', '#', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        return mb_strcut(trim($value), 0, $limit, 'UTF-8');
    }
}
