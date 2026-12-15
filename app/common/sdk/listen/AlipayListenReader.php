<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\util\Money;
use app\exception\ReceiptMessageException;
use InvalidArgumentException;
use JsonException;

/**
 * 支付宝手机通知的识别规则：收款通知取正文，其余通知取标题。
 * 与 alipay_receipt 一致地按本次金额之前的动作判断收支，备注只取四位识别码。
 */
final class AlipayListenReader
{
    public const SOURCES = ['com.eg.android.AlipayGphone'];

    /** 正文优先的标题；其余标题按标题本身解释。 */
    private const BODY_TITLES = ['收款通知'];

    /**
     * @param array<string,mixed> $content 已解密的通知正文
     * @return array{pay_type:string,event_key:string,trade_no:null,amount:int,paid_at:?string,remark:?string}
     * @throws ReceiptMessageException 模板、收支或金额不属于可识别收款
     */
    public function phone(array $content, string $from, int $timestamp, string $channelId): array
    {
        if (!is_string($content['title'] ?? null) || !is_string($content['msg'] ?? null)) {
            throw new ReceiptMessageException('invalid_message');
        }
        $text = in_array($content['title'], self::BODY_TITLES, true) ? $content['msg'] : $content['title'];
        if (
            !preg_match(
                '/(?:成功收款|收款到账|收款|到账|付款)\s*[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|$)/u',
                $text,
                $amount,
                PREG_OFFSET_CAPTURE,
            )
        ) {
            if ($this->looksRefund($text)) {
                throw new ListenIgnored('refund_notice');
            }
            throw new ReceiptMessageException('unsupported_message');
        }
        if ($this->outgoing($text, $amount[0][0], $amount[0][1])) {
            throw new ListenIgnored('refund_or_outgoing');
        }
        $remark = preg_match('/(?:备注|留言|附言|付款备注|收款备注)[:：\s]*([0-9]{4})/u', $text, $code)
            ? $code[1]
            : null;
        $reference = 'SF' .
            substr(hash('sha256', $channelId . '|' . $from . '|' . $timestamp . '|' . $content['msg']), 0, 30);
        try {
            $cents = Money::parse($amount[1][0]);
        } catch (InvalidArgumentException) {
            throw new ReceiptMessageException('invalid_message');
        }
        return [
            'pay_type' => 'alipay',
            'event_key' => $reference,
            'trade_no' => null,
            'amount' => $cents,
            'paid_at' => null,
            'remark' => $remark,
        ];
    }

    /** 退款、退回、提现、转出、支出类文案：可确认不是到账收款。 */
    private function looksRefund(string $text): bool
    {
        return preg_match('/(?:退款|退回|退还|提现|转出|支出)/u', $text) === 1;
    }

    /** 只判断本次金额之前的动作，不因收款后的备注或营销文案出现「退款」而拒绝。 */
    private function outgoing(string $text, string $match, int $offset): bool
    {
        $prefix = substr($text, 0, $offset);
        if (
            str_contains($match, '到账') &&
            preg_match('/(?:退款|退回|退还|提现|转出|支出)(?:款项|金额|通知|已|成功|完成|[\s:：，,])*$/u', $prefix)
        ) {
            return true;
        }
        return str_starts_with($match, '付款') &&
            preg_match(
                '/(?:你|您)(?:已经|已)?(?:向|给)[^:：,。；;\r\n]*$|(?:你|您)(?:已经|已)?$/u',
                $prefix,
            ) === 1;
    }

    /** 通知正文为 JSON 字符串时才取标题与正文，供拒绝指纹使用。 */
    public static function phoneText(string $content): array
    {
        try {
            $decoded = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [null, null];
        }
        if (!is_array($decoded)) {
            return [null, null];
        }
        return [
            is_string($decoded['title'] ?? null) ? $decoded['title'] : null,
            is_string($decoded['msg'] ?? null) ? $decoded['msg'] : null,
        ];
    }
}
