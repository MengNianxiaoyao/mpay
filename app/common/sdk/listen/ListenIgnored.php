<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use RuntimeException;

/**
 * 已认证且可明确判定的非收款通知（退款、退回、提现、转出、支出、向他人付款）。
 * 调用方确认收到后直接忽略：不定位订单、不写拒绝指纹；未知模板仍按 unsupported_message 记录诊断。
 */
final class ListenIgnored extends RuntimeException
{
    public function __construct(public readonly string $kind = 'non_receipt')
    {
        parent::__construct('来源消息属于可忽略的非收款通知');
    }
}
