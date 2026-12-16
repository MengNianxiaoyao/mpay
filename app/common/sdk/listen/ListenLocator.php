<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\constant\ApiResponseConstant;
use app\common\util\Money;
use app\exception\BusinessException;
use app\model\payment\PayOrder;
use app\repository\payment\trade\PayOrderRepository;
use DateTimeImmutable;
use LogicException;
use RuntimeException;

/**
 * 监听消息定位待付款单：只读取识别快照，不推进交易，也不写流水。
 * 与 wxpay_receipt、alipay_receipt 相同的唯一候选规则，拒绝原因带上金额、备注和候选数。
 */
final class ListenLocator
{
    /** 到账后 60 秒内新建的同额订单算歧义（时钟偏差或先付后建）。 */
    private const FALLBACK_BLOCK_AFTER_SECONDS = 60;
    /** 候选订单距到账时间（无到账时间时距接收时间）须超过该秒数，临近到期不兜底。 */
    private const FALLBACK_MIN_REMAINING_SECONDS = 30;

    public function __construct(private readonly PayOrderRepository $orders) {}

    /**
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @param bool $fallback 备注模式且通知未带四位备注时，可在保护窗口内唯一同额时按金额确认
     * @param int $validSeconds 付款有效期（秒），到账前同额旧单按该时长保护
     * @return array<string,mixed> 本次派发的只读订单快照
     * @throws BusinessException 没有唯一候选时拒绝；消息本身仍需由确认服务完成交易核验
     */
    public function locate(
        string $channelId,
        string $plugin,
        array $record,
        string $receivedAt,
        bool $fallback = false,
        int $validSeconds = 300,
    ): array {
        if ($channelId === '') {
            throw new LogicException('服务未注入通道');
        }
        $known = $this->orders->successfulForEvent($channelId, $plugin, $record['event_key']);
        if ($known !== null) {
            return $this->snapshot($known);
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
            $candidate = $this->snapshot($pay);
            $meta = $this->meta($candidate['ext_json']);
            if ($meta === null || $meta['receipt_amount'] !== $record['amount']) {
                continue;
            }
            if (
                $meta['match_mode'] === 'amount' ||
                ($record['remark'] !== null && $meta['remark'] === $record['remark'])
            ) {
                $candidates[] = $candidate;
                if (count($candidates) > 1) {
                    break;
                }
            }
        }
        if (count($candidates) === 1) {
            return $candidates[0];
        }
        if (count($candidates) > 1) {
            throw new BusinessException(
                $this->reason($record, count($candidates)),
                ApiResponseConstant::CONFLICT,
            );
        }
        if ($fallback && $record['remark'] === null) {
            return $this->fallback($channelId, $plugin, $record, $receivedAt, $validSeconds);
        }
        throw new BusinessException(
            $this->reason($record, 0),
            ApiResponseConstant::CONFLICT,
        );
    }

    /**
     * @param array<string,mixed> $pay 本次派发的只读订单快照
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @param array<string,mixed>|string $raw 已在入库前精简的来源证据
     * @return array<string,mixed>
     */
    public function result(array $pay, array $record, array|string $raw, string $receivedAt): array
    {
        return [
            'status' => 'success',
            'pay_no' => $pay['pay_no'],
            'paid_amount' => (int) ($pay['order_amount'] ?? 0),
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

    /**
     * 无备注金额兜底：保护窗口内同额订单只有一笔、候选本身在到账时处于付款窗口、
     * 仍是备注模式且到账时剩余有效期充足时才确认。
     * 窗口为到账时刻前一个付款有效期（缺省 300 秒，覆盖迟付旧单）到后 60 秒
     * （覆盖时钟偏差与先付后建）；无到账时间的手机通知以接收时间为基准。
     *
     * @param array{amount:int,paid_at:?string,trade_no:?string,remark:?string,pay_type:string,event_key:string} $record
     * @return array<string,mixed>
     */
    private function fallback(
        string $channelId,
        string $plugin,
        array $record,
        string $receivedAt,
        int $validSeconds,
    ): array {
        $center = new DateTimeImmutable($record['paid_at'] ?? $receivedAt);
        $centerAt = $center->format('Y-m-d H:i:s');
        $from = $center
            ->modify('-' . max(1, $validSeconds) . ' seconds')
            ->format('Y-m-d H:i:s');
        $until = $center
            ->modify('+' . self::FALLBACK_BLOCK_AFTER_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
        $rows = [];
        foreach (
            $this->orders->receiptCandidates($channelId, $plugin, $record['amount'], $from, $receivedAt, $until)
            as $pay
        ) {
            $rows[] = $this->snapshot($pay);
            if (count($rows) > 1) {
                break;
            }
        }
        $count = count($rows);
        if ($count !== 1) {
            throw new BusinessException(
                $this->reason($record, $count, '同额订单在保护窗口内'),
                ApiResponseConstant::CONFLICT,
            );
        }
        $pay = $rows[0];
        $requestAt = $pay['request_at'] ?? null;
        $expireAt = $pay['expire_at'] ?? null;
        if (
            !is_string($requestAt) ||
            !is_string($expireAt) ||
            $requestAt > $centerAt ||
            $expireAt <= $centerAt
        ) {
            throw new BusinessException(
                $this->reason($record, $count, '候选订单到账时不在付款窗口'),
                ApiResponseConstant::CONFLICT,
            );
        }
        $meta = $this->meta($pay['ext_json']);
        if ($meta === null || $meta['receipt_amount'] !== $record['amount'] || $meta['match_mode'] !== 'remark') {
            throw new BusinessException(
                $this->reason($record, $count, '候选订单不适用备注兜底'),
                ApiResponseConstant::CONFLICT,
            );
        }
        $deadline = $center
            ->modify('+' . self::FALLBACK_MIN_REMAINING_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
        if ($expireAt <= $deadline) {
            throw new BusinessException(
                $this->reason($record, $count, '候选订单剩余有效期不足'),
                ApiResponseConstant::CONFLICT,
            );
        }
        return $pay;
    }

    /**
     * 与 v1.4 的只读订单快照同构的数组投影，隔离模型对象，避免回调结果转换依赖模型实例。
     *
     * @return array{
     *     pay_no:string,
     *     request_at:?string,
     *     expire_at:?string,
     *     paid_at:?string,
     *     channel_order_no:?string,
     *     order_amount:int,
     *     ext_json:array<string,mixed>
     * }
     */
    private function snapshot(PayOrder $pay): array
    {
        $extension = $pay['ext_json'] ?? [];
        if (!is_array($extension)) {
            throw new RuntimeException('收款准备快照无效');
        }
        return [
            'pay_no' => (string) $pay['pay_no'],
            'request_at' => $pay['request_at'] ?? null,
            'expire_at' => $pay['expire_at'] ?? null,
            'paid_at' => $pay['paid_at'] ?? null,
            'channel_order_no' => $pay['channel_order_no'] ?? null,
            'order_amount' => $pay->originalAmount(),
            'ext_json' => $extension,
        ];
    }

    /** 拒绝原因只含识别值，不含平台正文；金额按元展示便于对照收款通知。 */
    private function reason(array $record, int $count, ?string $note = null): string
    {
        $remark = $record['remark'] === null ? '无' : (string) $record['remark'];
        $text = sprintf(
            '收款消息未匹配到唯一支付单：金额=%s 元，备注=%s，候选=%d',
            number_format($record['amount'] / 100, 2, '.', ''),
            $remark,
            $count,
        );
        return $note === null ? $text : $text . '；' . $note;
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
