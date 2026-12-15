<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\constant\ApiResponseConstant;
use app\common\util\Money;
use app\exception\BusinessException;
use app\model\payment\PayOrder;
use app\repository\payment\trade\PayOrderRepository;
use LogicException;
use RuntimeException;

/**
 * 监听消息定位待付款单：只读取识别快照，不推进交易，也不写流水。
 * 与 wxpay_receipt、alipay_receipt 相同的唯一候选规则，拒绝原因带上金额、备注和候选数。
 */
final class ListenLocator
{
    public function __construct(private readonly PayOrderRepository $orders) {}

    /**
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @throws BusinessException 没有唯一候选时拒绝；消息本身仍需由确认服务完成交易核验
     */
    public function locate(
        string $channelId,
        string $plugin,
        array $record,
        string $receivedAt,
        bool $fallback = false,
    ): PayOrder {
        if ($channelId === '') {
            throw new LogicException('服务未注入通道');
        }
        $known = $this->orders->successfulForEvent($channelId, $plugin, $record['event_key']);
        if ($known !== null) {
            return $known;
        }
        $candidates = [];
        foreach (
            $this->orders->receiptCandidates(
                $channelId,
                $plugin,
                $record['amount'],
                $record['paid_at'] ?? $receivedAt,
                $receivedAt,
            )
            as $pay
        ) {
            $meta = $this->meta($pay['ext_json'] ?? []);
            if ($meta === null || $meta['receipt_amount'] !== $record['amount']) {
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
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @param array<string,mixed> $raw 已在入库前精简的来源证据
     * @return array<string,mixed>
     */
    public function result(PayOrder $pay, array $record, array $raw, string $receivedAt): array
    {
        return [
            'status' => 'success',
            'pay_no' => $pay['pay_no'],
            'paid_amount' => $pay->originalAmount(),
            'chan_order_no' =>
                $record['trade_no'] ?? ($pay['channel_order_no'] ?? $record['event_key']),
            'chan_trade_no' => $record['trade_no'],
            'pay_type' => $record['pay_type'],
            'received_amount' => $record['amount'],
            'paid_at' => $record['paid_at'] ?? ($pay['paid_at'] ?? $receivedAt),
            'event_key' => $record['event_key'],
            'raw' => $raw,
        ];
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
     * 与收款准备写入的快照同构；部分字段缺失说明快照损坏，不能当普通未匹配处理。
     *
     * @param array<string,mixed> $extension
     * @return array{original_amount:int,receipt_amount:int,match_mode:string,remark:?string}|null
     */
    private function meta(array $extension): ?array
    {
        $meta = $extension['personal_receipt'] ?? [];
        if (!is_array($meta)) {
            throw new RuntimeException('收款准备快照无效');
        }
        if (
            array_intersect(
                ['original_amount', 'receipt_amount', 'match_mode', 'remark'],
                array_keys($meta),
            ) === []
        ) {
            return null;
        }
        if (
            !is_int($meta['original_amount'] ?? null) ||
            !is_int($meta['receipt_amount'] ?? null) ||
            $meta['original_amount'] < 1 ||
            $meta['receipt_amount'] < $meta['original_amount'] ||
            !in_array($meta['match_mode'] ?? null, ['amount', 'remark'], true) ||
            !array_key_exists('remark', $meta) ||
            ($meta['match_mode'] === 'remark' &&
                (!is_string($meta['remark']) ||
                    !preg_match('/^[0-9]{4}$/D', $meta['remark']) ||
                    $meta['receipt_amount'] !== $meta['original_amount'])) ||
            ($meta['match_mode'] === 'amount' && $meta['remark'] !== null)
        ) {
            throw new RuntimeException('收款准备快照不完整');
        }
        Money::assertRange($meta['receipt_amount']);
        return $meta;
    }
}
