<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\constant\ApiResponseConstant;
use app\common\dto\payment\PaymentConfirmation;
use app\common\interface\PaymentOrderInterface;
use app\exception\BusinessException;
use RuntimeException;

/**
 * 监听消息定位待付款单：只通过本次派发的只读授权读取候选，不推进交易，也不写流水。
 * 与 wxpay_receipt、alipay_receipt 相同的唯一候选规则，拒绝原因带上金额、备注和候选数。
 */
final class ListenLocator
{
    /**
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @param bool $fallback 备注模式且通知未带四位备注时，唯一同额待付单可按金额确认
     * @return array<string,mixed> 本次派发的只读订单快照
     * @throws BusinessException 没有唯一候选时拒绝；消息本身仍需由确认服务完成交易核验
     */
    public function locate(
        PaymentOrderInterface $access,
        array $record,
        string $receivedAt,
        bool $fallback = false,
    ): array {
        $known = $access->successfulForEvent($record['event_key']);
        if ($known !== null) {
            return $known;
        }
        $candidates = [];
        foreach (
            $access->receiptCandidates(
                $record['amount'],
                $record['paid_at'] ?? $receivedAt,
            )
            as $pay
        ) {
            $meta = $this->meta($pay);
            if ($meta === null || $meta['pay_amount'] !== $record['amount']) {
                continue;
            }
            $matched =
                $meta['match_mode'] === 'amount' ||
                ($record['remark'] !== null && $meta['remark'] === $record['remark']) ||
                // 无备注金额兜底：仅对备注模式订单、通知未带四位备注时生效；多笔同额仍按候选数拒绝。
                ($fallback && $record['remark'] === null && $meta['match_mode'] === 'remark');
            if ($matched) {
                $candidates[] = $pay;
                if (count($candidates) > 1) {
                    break;
                }
            }
        }
        if (count($candidates) !== 1) {
            throw new BusinessException(
                $this->reason($record, count($candidates)),
                ApiResponseConstant::CONFLICT,
            );
        }
        return $candidates[0];
    }

    /**
     * @param array<string,mixed> $pay 本次派发的只读订单快照
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @param array<string,mixed>|string $raw 已在入库前精简的来源证据
     */
    public function result(array $pay, array $record, array|string $raw, string $receivedAt): PaymentConfirmation
    {
        return new PaymentConfirmation(
            payNo: $pay['pay_no'],
            payType: $record['pay_type'],
            orderAmount: (int) $pay['order_amount'],
            receivedAmount: $record['amount'],
            paidAt: $record['paid_at'] ?? ($pay['paid_at'] ?? $receivedAt),
            channelOrderNo: $record['trade_no'] ?? ($pay['channel_order_no'] ?? $record['event_key']),
            channelTradeNo: $record['trade_no'],
            eventKey: $record['event_key'],
            raw: $raw,
        );
    }

    /** 拒绝原因只含识别值，不含平台正文；金额按元展示便于对照收款通知。 */
    private function reason(array $record, int $count): string
    {
        $remark = $record['remark'] === null ? '无' : (string) $record['remark'];
        return sprintf(
            '收款消息未匹配到唯一支付单：金额=%s 元，备注=%s，候选=%d',
            number_format($record['amount'] / 100, 2, '.', ''),
            $remark,
            $count,
        );
    }

    /**
     * 订单快照由核心提供，识别方式与备注属于本插件私有数据；部分字段缺失说明快照损坏。
     *
     * @param array<string,mixed> $pay
     * @return array{match_mode:string,remark:?string,order_amount:int,pay_amount:int}|null
     */
    private function meta(array $pay): ?array
    {
        $plugin = $pay['plugin_data'] ?? [];
        if (!is_array($plugin)) {
            throw new RuntimeException('收款准备快照无效');
        }
        if ($plugin === []) {
            return null;
        }
        $meta = [
            'order_amount' => (int) ($pay['order_amount'] ?? 0),
            'pay_amount' => (int) ($pay['pay_amount'] ?? 0),
        ] + $plugin;
        if (
            !in_array($meta['match_mode'] ?? null, ['amount', 'remark'], true) ||
            !array_key_exists('remark', $meta) ||
            ($meta['match_mode'] === 'remark' &&
                (!is_string($meta['remark']) ||
                    !preg_match('/^[0-9]{4}$/D', $meta['remark']) ||
                    $meta['pay_amount'] !== $meta['order_amount'])) ||
            ($meta['match_mode'] === 'amount' && $meta['remark'] !== null)
        ) {
            throw new RuntimeException('收款准备快照不完整');
        }
        return $meta;
    }
}
