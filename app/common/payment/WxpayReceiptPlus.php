<?php

declare(strict_types=1);

namespace app\common\payment;

use app\common\base\BasePayment;
use app\common\constant\ApiResponseConstant;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\dto\payment\RefundRequest;
use app\common\dto\payment\RefundResult;
use app\common\interface\PaymentInterface;
use app\common\interface\PaymentOrderInterface;
use app\common\sdk\listen\ListenContract;
use app\common\sdk\listen\ListenEvidence;
use app\common\sdk\listen\ListenFingerprint;
use app\common\sdk\listen\ListenIgnored;
use app\common\sdk\listen\ListenLocator;
use app\common\sdk\listen\WechatListenReader;
use app\common\util\Clock;
use app\common\validation\SmsForwarderValidator;
use app\exception\BusinessException;
use app\exception\ReceiptMessageException;
use app\exception\UnsupportedPaymentOperationException;
use JsonException;
use think\Request;
use think\Response;

/**
 * 微信监听增强：识别规则表、字段容错和拒绝诊断独立维护，收款准备与资金分配仍由 wxpay_receipt 执行。
 * 配置字段、匹配方式和商户应答与 wxpay_receipt 一致，设备只需把通知地址换到本通道。
 */
final class WxpayReceiptPlus extends BasePayment implements PaymentInterface
{
    /** @var array<string,mixed> 配置字段由 wxpay_receipt 提供，避免两套识别值规则分叉。 */
    protected array $paymentInfo = [
        'code' => 'wxpay_receipt_plus',
        'name' => '微信监听增强',
        'version' => '1.2.5',
        'pay_types' => ['wxpay'],
        'description' =>
            '基于「微信手机/PC 收款监听」的识别增强版本：公众号模板改为规则表，金额写法与入账账户判定放宽，' .
            '未识别的消息在回调日志中留下模板指纹（标题与字段名，数字已掩码）。' .
            '收款码、备注分配、金额匹配与订单准备仍由原插件执行，与原通道行为一致。',
        'config_schema' => [],
    ];

    public function __construct(
        private readonly WechatReceiptPayment $inner,
        private readonly WechatListenReader $reader,
        private readonly ListenEvidence $evidence,
        private readonly ListenLocator $locator,
        private readonly SmsForwarderValidator $notificationValidator,
        private readonly Clock $clock,
    ) {}

    /** 配置字段沿用原插件定义，并追加仅增强插件使用的无备注金额兜底开关。 */
    public function getConfigSchema(): array
    {
        $schema = $this->inner->getConfigSchema();
        $schema[] = [
            'type' => 'switch',
            'field' => 'remark_amount_fallback',
            'title' => '无备注金额兜底',
            'value' => false,
            'validate' => ['boolean'],
            'visible_when' => ['field' => 'receipt_match_mode', 'value' => 'remark'],
            'help' =>
                '开启后，付款通知未带四位备注时，仅当到账时间前一个付款有效期（付款有效期配置）内无未成功 ' .
                '同额单、后 60 秒内无新建同额单、候选订单在到账时处于付款有效期且距到期超过 30 秒时按金额确认；' .
                '无到账时间的手机通知按接收时间判断。多笔同额或处于窗口边界一律拒绝。仅建议在付款人常忘记填备注时开启。',
        ];
        return $schema;
    }

    public function init(array $config): void
    {
        parent::init($config);
        $this->inner->init($config);
        ListenContract::assertSchema($this->inner->getName(), $this->inner->getConfigSchema());
    }

    public function requiresReceipt(): bool
    {
        return $this->inner->requiresReceipt();
    }

    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult
    {
        return $this->inner->pay($order, $access);
    }

    public function query(array $order): array
    {
        return $this->inner->query($order);
    }

    public function close(array $order): array
    {
        return $this->inner->close($order);
    }

    public function refund(RefundRequest $order): RefundResult
    {
        return $this->inner->refund($order);
    }

    public function notifySuccess(): string|Response
    {
        return $this->inner->notifySuccess();
    }

    public function notifyFail(string $message): string|Response
    {
        return $this->inner->notifyFail($message);
    }

    /**
     * 先按来源认证，再交给规则表识别；未通过认证的请求保持原样，不写业务回调诊断。
     *
     * @param Request|array<string,mixed> $payload
     * @param array{channel_id:string,received_at:string,pay_no?:string} $context
     * @return list<\app\common\dto\payment\PaymentConfirmation>|array{listening:bool,package_name:string,device_name:string,client:string}
     */
    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array
    {
        if (!($payload instanceof Request) || $access === null) {
            throw new UnsupportedPaymentOperationException();
        }
        try {
            $message = $this->notificationValidator->validateInput(
                $payload->post(),
                (string) $this->getConfig('sms_forwarder_secret', ''),
                WechatListenReader::SOURCES,
                $this->clock->now(),
                (int) $this->getConfig('sms_forwarder_time_tolerance', 30),
            );
            try {
                $content = json_decode($message['content'], true, 24, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new ReceiptMessageException('invalid_message');
            }
            if (!is_array($content)) {
                throw new ReceiptMessageException('invalid_message');
            }
            $heartbeat = $this->notificationValidator->heartbeat($content, $message['from']);
            if ($heartbeat !== null) {
                return $heartbeat;
            }
            $channelId = (string) $context['channel_id'];
            // 同一认证入口接收手机与 PC；认证后按明确的发送方选择规则分支。
            $record = in_array(
                $message['from'],
                [WechatListenReader::PAY_ACCOUNT, WechatListenReader::RECEIPT_ACCOUNT],
                true,
            )
                ? $this->reader->pc(
                    $message['from'],
                    $content,
                    $channelId,
                    $this->clock->now()->getTimestamp(),
                )
                : $this->reader->phone($content, $message['from'], $message['timestamp'], $channelId);
        } catch (ListenIgnored) {
            // 已认证的退款、支出类通知：确认收到即可，不定位订单，也不留拒绝指纹。
            return [];
        } catch (ReceiptMessageException $error) {
            throw $this->reject($payload, $error);
        }
        $receivedAt = (string) $context['received_at'];
        $pay = $this->locator->locate(
            $access,
            $record,
            $receivedAt,
            $this->getConfig('remark_amount_fallback') === true,
            (int) $this->getConfig('receipt_valid_seconds', 300),
        );
        return [
            $this->locator->result($pay, $record, $this->evidence->compact($payload->post()), $receivedAt),
        ];
    }

    /**
     * 已认证但未识别的消息改写为带指纹的业务拒绝：回调日志可读，应答仍是 400。
     * 验签、时效与来源不符仍按原异常上抛，不进入业务回调记录。
     */
    private function reject(Request $request, ReceiptMessageException $error): \Throwable
    {
        if ($error->isUnauthenticated()) {
            return $error;
        }
        $post = $request->post();
        $from = is_string($post['from'] ?? null) ? $post['from'] : '';
        $content = is_string($post['content'] ?? null) ? $post['content'] : '';
        $title = null;
        $text = null;
        $keys = [];
        if (in_array($from, [WechatListenReader::PAY_ACCOUNT, WechatListenReader::RECEIPT_ACCOUNT], true)) {
            try {
                $envelope = json_decode($content, true, 24, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $envelope = null;
            }
            if (is_array($envelope)) {
                [$title, $keys] = $this->reader->pcFields($envelope);
            }
        } else {
            [$title, $text] = WechatListenReader::phoneText($content);
        }
        return new BusinessException(
            '来源消息未识别（' .
                $error->reasonCode .
                '）：' .
                ListenFingerprint::describe($from, $title, $keys, $text),
            ApiResponseConstant::BAD_REQUEST,
        );
    }
}
