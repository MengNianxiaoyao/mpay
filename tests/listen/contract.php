<?php

declare(strict_types=1);

/**
 * 监听增强插件的可重复检查：模板回放、拒绝指纹、配置契约、下单分配与确认 DTO。
 *
 * 用法（容器内）：docker exec mpay-php php /var/www/html/tests/listen/contract.php
 * 合并上游后先跑本脚本；任何 FAIL 都表示 WechatReceiptPayment / AlipayReceiptPayment
 * 的模板、配置字段或插件接口已变化，需要先适配再启用通道。
 */

use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\interface\PaymentOrderInterface;
use app\common\payment\AlipayReceiptPlus;
use app\common\payment\WxpayReceiptPlus;
use app\common\sdk\listen\AlipayListenReader;
use app\common\sdk\listen\ListenContract;
use app\common\sdk\listen\ListenFingerprint;
use app\common\sdk\listen\ListenIgnored;
use app\common\sdk\listen\ListenLocator;
use app\common\sdk\listen\WechatListenReader;
use app\exception\BusinessException;
use app\exception\ReceiptMessageException;
use app\service\payment\plugin\PaymentPluginFactoryService;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = new think\App($root . DIRECTORY_SEPARATOR);
$app->initialize();

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' -> ' . $detail) . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
};

$now = 1797250600;
$config = [
    'receipt_match_mode' => 'remark',
    'receipt_valid_seconds' => 600,
    'amount_offset_max' => 99,
    'receipt_qrcode_content' => 'https://example.invalid/qr',
    'sms_forwarder_secret' => 'contract-test-secret',
    'sms_forwarder_time_tolerance' => 30,
];

/** 生成一条公众号消息信封；首行为 topline，其余为 lines。pubTime 非空时写入到账/发布时间。 */
$envelope = static function (string $account, string $title, array $rows, int $time, ?int $pubTime = null): array {
    $topline = '<topline><key><word><![CDATA[' . $rows[0][0] . ']]></word></key>'
        . '<value><word><![CDATA[' . $rows[0][1] . ']]></word></value></topline>';
    $lines = '';
    foreach (array_slice($rows, 1) as $row) {
        $lines .= '<line><key><word><![CDATA[' . $row[0] . ']]></word></key>'
            . '<value><word><![CDATA[' . $row[1] . ']]></word></value></line>';
    }
    $item = $pubTime === null ? '' : '<item><pub_time>' . $pubTime . '</pub_time></item>';
    $xml = '<msg><fromusername><![CDATA[' . $account . ']]></fromusername>'
        . '<appinfo><appname><![CDATA[微信收款助手]]></appname></appinfo>'
        . '<appmsg><title><![CDATA[' . $title . ']]></title><mmreader>'
        . '<category><name><![CDATA[微信收款助手]]></name></category>'
        . '<publisher><username><![CDATA[' . $account . ']]></username></publisher>'
        . $item
        . '<template_detail><line_content>' . $topline . '<lines>' . $lines . '</lines>'
        . '</line_content></template_detail></mmreader></appmsg></msg>';

    return [
        'event' => 'wxtool.officialAccount.message',
        'account' => ['username' => $account],
        'message' => [
            'username' => $account,
            'senderUsername' => $account,
            'source' => 'message',
            'isFallback' => false,
            'direction' => 'incoming',
            'createTime' => $time,
            'sortSeq' => $time * 1000,
            'localId' => 89,
            'content' => $xml,
        ],
        'delivery' => [
            'id' => 'delivery_test',
            'messageKey' => '1:' . $account . ':' . ($time * 1000) . ':' . $time . ':89',
        ],
    ];
};

/** 仅实现本次派发需要的只读授权；准备回调直接返回分配结果。 */
$access = static function (array $pending, string $now): PaymentOrderInterface {
    return new class($pending, $now) implements PaymentOrderInterface {
        public function __construct(private array $pending, private string $now) {}
        public function prepare(callable $allocate): array
        {
            return $allocate($this->pending, new DateTimeImmutable($this->now));
        }
        public function savePluginData(array $data): void {}
        public function receiptCandidates(int $amount, string $paidAt, ?string $paidUntil = null): iterable
        {
            foreach ($this->pending as $row) {
                if ($row['pay_amount'] !== $amount) {
                    continue;
                }
                if (($row['request_at'] ?? '') > ($paidUntil ?? $paidAt)) {
                    continue;
                }
                if (($row['expire_at'] ?? '') <= $paidAt) {
                    continue;
                }
                yield $row;
            }
        }
        public function successfulForEvent(string $eventKey): ?array
        {
            return null;
        }
    };
};

$reader = $app->make(WechatListenReader::class);
$receipt = WechatListenReader::RECEIPT_ACCOUNT;
$personal = WechatListenReader::PAY_ACCOUNT;

// 1. 店员消息：经营账户与「备注」字段
$record = $reader->pc(
    $receipt,
    $envelope($receipt, '[店员消息]收款到账4.00元', [
        ['收款金额', '￥4.00'],
        ['收款店铺', '示例店铺'],
        ['备注', '3165'],
        ['说明', '已存入店长示例(**闽)的经营账户'],
    ], $now),
    'chan-test',
    $now,
);
$check('店员消息金额', $record['amount'] === 400, (string) $record['amount']);
$check('店员消息备注', $record['remark'] === '3165', var_export($record['remark'], true));
$check('店员消息事件键', preg_match('/^WX[0-9a-f]{40}$/D', $record['event_key']) === 1, $record['event_key']);
// 1.0 到账时间取公众号消息 pub_time（早于外层 createTime），精简证据仍保留 pub_time
$pubEnvelope = $envelope($receipt, '[店员消息]收款到账4.00元', [
    ['收款金额', '￥4.00'],
    ['收款店铺', '示例店铺'],
    ['备注', '3165'],
    ['说明', '已存入店长示例(**闽)的经营账户'],
], $now, $now - 120);
$pubRecord = $reader->pc($receipt, $pubEnvelope, 'chan-test', $now);
$check(
    '到账时间取 pub_time',
    $pubRecord['paid_at'] === date('Y-m-d H:i:s', $now - 120),
    (string) $pubRecord['paid_at'],
);
$compacted = $app->make(app\common\sdk\listen\ListenEvidence::class)->compact([
    'from' => $receipt,
    'content' => json_encode($pubEnvelope, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
]);
$compactedXml = json_decode($compacted['content'], true, 64, JSON_THROW_ON_ERROR)['message']['content'] ?? '';
$check('精简证据保留 pub_time', str_contains($compactedXml, '<pub_time>' . ($now - 120) . '</pub_time>'), $compactedXml);
// 1.1 已确认真实店员消息只入经营账户；入零钱的说明不作为店员到账
try {
    $reader->pc(
        $receipt,
        $envelope($receipt, '[店员消息]收款到账4.00元', [
            ['收款金额', '￥4.00'],
            ['收款店铺', '示例店铺'],
            ['备注', '3165'],
            ['说明', '已存入店长示例(**闽)的零钱'],
        ], $now),
        'chan-test',
        $now,
    );
    $check('店员消息零钱拒绝', false);
} catch (ReceiptMessageException $error) {
    $check('店员消息零钱拒绝', $error->reasonCode === 'unsupported_message', $error->reasonCode);
}

// 2. 个人收款码：标题无「¥」前缀（原插件只接受 ¥ 前缀）
$record = $reader->pc(
    $personal,
    $envelope($personal, '个人收款码到账4.00元', [
        ['收款金额', '￥4.00'],
        ['备注', '已存入零钱，收款成功'],
        ['付款方备注', '3165'],
    ], $now),
    'chan-test',
    $now,
);
$check(
    '个人收款码无 ¥ 标题',
    $record['amount'] === 400 && $record['remark'] === '3165',
    (string) $record['amount'] . '/' . var_export($record['remark'], true),
);

// 2.1 经营码「微信支付收款」只入经营账户，零钱说明拒绝
$businessRows = [['收款金额', '￥4.00'], ['备注', '已存入经营账户，收款成功'], ['付款方备注', '3165']];
$record = $reader->pc(
    $receipt,
    $envelope($receipt, '微信支付收款4.00元', $businessRows, $now),
    'chan-test',
    $now,
);
$check(
    '经营码收款经营账户',
    $record['amount'] === 400 && $record['remark'] === '3165',
    (string) $record['amount'] . '/' . var_export($record['remark'], true),
);
try {
    $reader->pc(
        $receipt,
        $envelope($receipt, '微信支付收款4.00元', [
            ['收款金额', '￥4.00'],
            ['备注', '已存入零钱，收款成功'],
            ['付款方备注', '3165'],
        ], $now),
        'chan-test',
        $now,
    );
    $check('经营码收款零钱拒绝', false);
} catch (ReceiptMessageException $error) {
    $check('经营码收款零钱拒绝', $error->reasonCode === 'unsupported_message', $error->reasonCode);
}

// 3. 手机通知：正向与退款拒绝
$phone = $reader->phone(
    ['title' => '微信收款助手', 'msg' => '微信收款助手：收款到账4.00元。'],
    'com.tencent.mm',
    1797250600000,
    'chan-test',
);
$check('手机收款到账', $phone['amount'] === 400, (string) $phone['amount']);
try {
    $reader->phone(
        ['title' => '微信支付', 'msg' => '微信支付：退款到账4.00元'],
        'com.tencent.mm',
        1797250600000,
        'chan-test',
    );
    $check('手机退款通知忽略', false);
} catch (ListenIgnored) {
    $check('手机退款通知忽略', true);
} catch (ReceiptMessageException $error) {
    $check('手机退款通知忽略', false, $error->reasonCode);
}

// 3.1 PC 店员退款通知（经营账户退款发起/成功）：标题即可判定非收款
foreach (['[店员消息]经营账户退款发起通知', '[店员消息]经营账户退款成功通知'] as $refundTitle) {
    try {
        $reader->pc(
            $receipt,
            $envelope($receipt, $refundTitle, [
                ['退款金额', '￥4.00'],
                ['顾客名称', '测试顾客'],
                ['成功时间', '2026-12-15 16:28:00'],
                ['说明', '已原路退回'],
            ], $now),
            'chan-test',
            $now,
        );
        $check('PC 退款通知忽略 ' . $refundTitle, false);
    } catch (ListenIgnored) {
        $check('PC 退款通知忽略 ' . $refundTitle, true);
    } catch (ReceiptMessageException $error) {
        $check('PC 退款通知忽略 ' . $refundTitle, false, $error->reasonCode);
    }
}

// 4. 支付宝通知
$alipay = $app->make(AlipayListenReader::class)->phone(
    ['title' => '收款通知', 'msg' => '支付宝成功收款4.00元，备注：3165'],
    'com.eg.android.AlipayGphone',
    1797250600000,
    'chan-test',
);
$check(
    '支付宝收款',
    $alipay['amount'] === 400 && $alipay['remark'] === '3165',
    (string) $alipay['amount'] . '/' . var_export($alipay['remark'], true),
);
try {
    $app->make(AlipayListenReader::class)->phone(
        ['title' => '退款成功通知', 'msg' => '您有一笔4.00元的退款已退回原支付账户'],
        'com.eg.android.AlipayGphone',
        1797250600000,
        'chan-test',
    );
    $check('支付宝退款通知忽略', false);
} catch (ListenIgnored) {
    $check('支付宝退款通知忽略', true);
} catch (ReceiptMessageException $error) {
    $check('支付宝退款通知忽略', false, $error->reasonCode);
}

// 5. 指纹只留骨架
$fingerprint = ListenFingerprint::describe('com.tencent.mm', '[店员消息]收款到账4.00元', ['收款金额'], '收款到账4.00元');
$check('指纹数字掩码', str_contains($fingerprint, '#') && !str_contains($fingerprint, '4.00'), $fingerprint);

// 6. 配置契约：内嵌插件仍提供所需字段，缺少时明确拒绝
$factory = $app->make(PaymentPluginFactoryService::class);
$codes = $factory->codes();
$check(
    '增强插件已注册',
    in_array('wxpay_receipt_plus', $codes, true) && in_array('alipay_receipt_plus', $codes, true),
    implode(',', $codes),
);
foreach (['wxpay_receipt', 'alipay_receipt'] as $code) {
    $fields = [];
    foreach ($factory->definition($code)->configSchema as $field) {
        $fields[$field['field']] = true;
    }
    $missing = array_diff(ListenContract::REQUIRED_FIELDS, array_keys($fields));
    $check($code . ' 配置字段齐全', $missing === [], implode('、', $missing));
}
$wxPlusSchema = $factory->definition('wxpay_receipt_plus')->configSchema;
$wxInnerSchema = $factory->definition('wxpay_receipt')->configSchema;
$check(
    '微信增强配置透传',
    array_slice($wxPlusSchema, 0, count($wxInnerSchema)) === $wxInnerSchema &&
        in_array('remark_amount_fallback', array_column($wxPlusSchema, 'field'), true),
);
$aliPlusSchema = $factory->definition('alipay_receipt_plus')->configSchema;
$aliInnerSchema = $factory->definition('alipay_receipt')->configSchema;
$check(
    '支付宝增强配置透传',
    array_slice($aliPlusSchema, 0, count($aliInnerSchema)) === $aliInnerSchema &&
        in_array('remark_amount_fallback', array_column($aliPlusSchema, 'field'), true),
);
try {
    ListenContract::assertSchema('缺失字段的插件', [
        ['field' => 'receipt_match_mode', 'type' => 'select', 'title' => '匹配方式'],
    ]);
    $check('契约缺少字段时报错', false);
} catch (BusinessException $error) {
    $check('契约缺少字段时报错', str_contains($error->getMessage(), 'sms_forwarder_secret'), $error->getMessage());
}

// 7. init 在字段齐全时通过
foreach ([WxpayReceiptPlus::class, AlipayReceiptPlus::class] as $class) {
    try {
        $plugin = $app->make($class, [], true);
        $plugin->init($config);
        $check($class . ' init', $plugin->requiresReceipt() === true);
    } catch (Throwable $error) {
        $check($class . ' init', false, $error->getMessage());
    }
}

// 8. 下单分配仍由内嵌插件执行：备注模式分配到四位备注与展示材料
$wx = $app->make(WxpayReceiptPlus::class, [], true);
$wx->init($config);
$request = new PaymentRequest(
    payNo: 'P2026121421253993445',
    bizNo: 'B1',
    channelId: '4',
    payType: 'wxpay',
    orderAmount: 400,
    subject: '检查',
    expireAt: '2026-12-14 22:00:00',
    notifyUrl: 'https://mpay.example/api/pay/4/notify',
    returnUrl: 'https://mpay.example/cashier/pay/x',
    clientIp: null,
    device: 'pc',
    submitType: 'page',
    assets: [],
    pluginData: [],
    isRetry: false,
);
$result = $wx->pay($request, $access([], '2026-12-14 21:25:00'));
$params = $result->presentation['pay_params'] ?? [];
$check(
    '微信增强下单分配备注',
    $result->action === 'display_qrcode' &&
        ($params['instruction'] ?? null) === 'manual_remark' &&
        preg_match('/^[0-9]{4}$/D', (string) ($params['remark'] ?? '')) === 1,
    json_encode($params, JSON_UNESCAPED_UNICODE),
);

$ali = $app->make(AlipayReceiptPlus::class, [], true);
$ali->init($config);
$aliResult = $ali->pay(
    new PaymentRequest(
        payNo: 'P2026121421253993446',
        bizNo: 'B2',
        channelId: '5',
        payType: 'alipay',
        orderAmount: 400,
        subject: '检查',
        expireAt: '2026-12-14 22:00:00',
        notifyUrl: 'https://mpay.example/api/pay/5/notify',
        returnUrl: 'https://mpay.example/cashier/pay/y',
        clientIp: null,
        device: 'mobile',
        submitType: 'page',
        assets: [],
        pluginData: [],
        isRetry: false,
    ),
    $access([], '2026-12-14 21:25:00'),
);
$aliParams = $aliResult->presentation['pay_params'] ?? [];
$check(
    '支付宝增强下单分配备注',
    $aliResult->product === 'alipay_qrcode' &&
        ($aliParams['instruction'] ?? null) === 'manual_remark' &&
        preg_match('/^[0-9]{4}$/D', (string) ($aliParams['remark'] ?? '')) === 1,
    json_encode($aliParams, JSON_UNESCAPED_UNICODE),
);

// 9. 回调定位与确认 DTO：只按只读候选和插件私有数据匹配
$record = $reader->pc(
    $receipt,
    $envelope($receipt, '[店员消息]收款到账4.00元', [
        ['收款金额', '￥4.00'],
        ['收款店铺', '示例店铺'],
        ['备注', '3165'],
        ['说明', '已存入店长示例(**闽)的经营账户'],
    ], $now),
    'chan-test',
    $now,
);
$locator = $app->make(ListenLocator::class);
$candidate = [
    'pay_no' => 'P2026121421253993445',
    'order_amount' => 400,
    'pay_amount' => 400,
    'plugin_data' => ['match_mode' => 'remark', 'remark' => '3165'],
    'channel_order_no' => null,
    'paid_at' => null,
    'request_at' => '2026-12-14 20:10:00',
    'expire_at' => '2026-12-14 22:00:00',
];
$located = $locator->locate($access([$candidate], '2026-12-14 21:25:00'), $record, '2026-12-14 21:26:43');
$check('定位唯一候选', ($located['pay_no'] ?? null) === 'P2026121421253993445', var_export($located, true));
$confirmation = $locator->result($located, $record, ['from' => $receipt], '2026-12-14 21:26:43');
$check(
    '确认 DTO',
    $confirmation instanceof PaymentConfirmation &&
        $confirmation->orderAmount === 400 &&
        $confirmation->receivedAmount === 400 &&
        $confirmation->eventKey === $record['event_key'] &&
        $confirmation->channelOrderNo === $record['event_key'],
    $confirmation->payNo,
);
$wrong = $candidate;
$wrong['plugin_data']['remark'] = '9999';
try {
    $locator->locate($access([$wrong], '2026-12-14 21:25:00'), $record, '2026-12-14 21:26:43');
    $check('备注不符拒绝', false);
} catch (BusinessException $error) {
    $check('备注不符拒绝', str_contains($error->getMessage(), '备注=3165'), $error->getMessage());
}

// 9.1 无备注金额兜底：仅通知未带四位备注、备注模式订单且通道内唯一同额时生效
$noRemark = $record;
$noRemark['remark'] = null;
try {
    $locator->locate($access([$candidate], '2026-12-14 21:25:00'), $noRemark, '2026-12-14 21:26:43');
    $check('兜底默认关闭', false);
} catch (BusinessException $error) {
    $check('兜底默认关闭', str_contains($error->getMessage(), '候选=0'), $error->getMessage());
}
$fallbackHit = $locator->locate(
    $access([$candidate], '2026-12-14 21:25:00'),
    $noRemark,
    '2026-12-14 21:26:43',
    true,
);
$check('无备注唯一金额兜底', ($fallbackHit['pay_no'] ?? null) === 'P2026121421253993445', var_export($fallbackHit, true));
$second = $candidate;
$second['pay_no'] = 'P2026121421253993447';
$second['plugin_data']['remark'] = '8888';
try {
    $locator->locate($access([$candidate, $second], '2026-12-14 21:25:00'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底多笔同额拒绝', false);
} catch (BusinessException $error) {
    $check('兜底多笔同额拒绝', str_contains($error->getMessage(), '候选=2'), $error->getMessage());
}
$filledWrong = $record;
$filledWrong['remark'] = '9999';
try {
    $locator->locate($access([$candidate], '2026-12-14 21:25:00'), $filledWrong, '2026-12-14 21:26:43', true);
    $check('兜底不覆盖已填错误备注', false);
} catch (BusinessException $error) {
    $check('兜底不覆盖已填错误备注', str_contains($error->getMessage(), '备注=9999'), $error->getMessage());
}

// 9.2 混合场景：多笔同额待付时，带备注按备注精确命中；无备注不误配，唯一剩余时兜底
$candidateB = $candidate;
$candidateB['pay_no'] = 'P2026121421253993448';
$candidateB['plugin_data']['remark'] = '4444';
$hitA = $locator->locate($access([$candidate, $candidateB], '2026-12-14 21:25:00'), $record, '2026-12-14 21:26:43', true);
$check('同额多笔按备注精确命中', ($hitA['pay_no'] ?? null) === 'P2026121421253993445', var_export($hitA['pay_no'] ?? null, true));
$hitBRecord = $record;
$hitBRecord['remark'] = '4444';
$hitB = $locator->locate($access([$candidate, $candidateB], '2026-12-14 21:25:00'), $hitBRecord, '2026-12-14 21:26:43', false);
$check('同额多笔按另一备注命中', ($hitB['pay_no'] ?? null) === 'P2026121421253993448', var_export($hitB['pay_no'] ?? null, true));
try {
    $locator->locate($access([$candidate, $candidateB], '2026-12-14 21:25:00'), $noRemark, '2026-12-14 21:26:43', true);
    $check('同额多笔无备注不误配', false);
} catch (BusinessException $error) {
    $check('同额多笔无备注不误配', str_contains($error->getMessage(), '候选=2'), $error->getMessage());
}
$remaining = $locator->locate($access([$candidateB], '2026-12-14 21:25:00'), $noRemark, '2026-12-14 21:26:43', true);
$check('同额剩余唯一无备注兜底', ($remaining['pay_no'] ?? null) === 'P2026121421253993448', var_export($remaining['pay_no'] ?? null, true));

// 9.3 兜底收紧（真实到账时间）：到账前 300 秒/后 60 秒窗口、候选当时在付款窗口、到账时刻剩余有效期
$expiredBlocker = $candidate;
$expiredBlocker['pay_no'] = 'P2026121421253993449';
$expiredBlocker['plugin_data']['remark'] = '5555';
$expiredBlocker['request_at'] = '2026-12-14 20:05:00';
$expiredBlocker['expire_at'] = '2026-12-14 20:16:20';
try {
    $locator->locate($access([$candidate, $expiredBlocker], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底保护窗口内过期同额拒绝', false);
} catch (BusinessException $error) {
    $check('兜底保护窗口内过期同额拒绝', str_contains($error->getMessage(), '同额订单在保护窗口内'), $error->getMessage());
}
$newBlocker = $candidate;
$newBlocker['pay_no'] = 'P2026121421253993450';
$newBlocker['plugin_data']['remark'] = '6666';
$newBlocker['request_at'] = '2026-12-14 20:17:10';
try {
    $locator->locate($access([$candidate, $newBlocker], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底新建同额保护拒绝', false);
} catch (BusinessException $error) {
    $check('兜底新建同额保护拒绝', str_contains($error->getMessage(), '同额订单在保护窗口内'), $error->getMessage());
}
$staleBlocker = $candidate;
$staleBlocker['pay_no'] = 'P2026121421253993453';
$staleBlocker['plugin_data']['remark'] = '5555';
$staleBlocker['request_at'] = '2026-12-14 20:05:00';
$staleBlocker['expire_at'] = '2026-12-14 20:14:40';
try {
    $locator->locate($access([$candidate, $staleBlocker], '2026-12-14 20:14:00'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底迟付过期同额（5 分钟内）拒绝', false);
} catch (BusinessException $error) {
    $check('兜底迟付过期同额（5 分钟内）拒绝', str_contains($error->getMessage(), '同额订单在保护窗口内'), $error->getMessage());
}
$nearExpiry = $candidate;
$nearExpiry['expire_at'] = '2026-12-14 20:17:00';
try {
    $locator->locate($access([$nearExpiry], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底到账时剩余有效期不足拒绝', false);
} catch (BusinessException $error) {
    $check('兜底到账时剩余有效期不足拒绝', str_contains($error->getMessage(), '剩余有效期不足'), $error->getMessage());
}
$lateNotice = $candidate;
$lateNotice['expire_at'] = '2026-12-14 20:17:20';
$hitLate = $locator->locate($access([$lateNotice], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
$check('兜底按到账时刻判有效期，迟到通知仍可命中', ($hitLate['pay_no'] ?? null) === 'P2026121421253993445', var_export($hitLate['pay_no'] ?? null, true));
$futureOnly = $candidate;
$futureOnly['pay_no'] = 'P2026121421253993454';
$futureOnly['plugin_data']['remark'] = '8888';
$futureOnly['request_at'] = '2026-12-14 20:17:10';
try {
    $locator->locate($access([$futureOnly], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
    $check('兜底先付后建单不误配', false);
} catch (BusinessException $error) {
    $check('兜底先付后建单不误配', str_contains($error->getMessage(), '候选订单到账时不在付款窗口'), $error->getMessage());
}
$oldExpired = $candidate;
$oldExpired['pay_no'] = 'P2026121421253993451';
$oldExpired['plugin_data']['remark'] = '7777';
$oldExpired['request_at'] = '2026-12-14 19:50:00';
$oldExpired['expire_at'] = '2026-12-14 20:05:00';
$hitOld = $locator->locate($access([$candidate, $oldExpired], '2026-12-14 20:15:40'), $noRemark, '2026-12-14 21:26:43', true);
$check('兜底 5 分钟窗口外旧单不阻止', ($hitOld['pay_no'] ?? null) === 'P2026121421253993445', var_export($hitOld['pay_no'] ?? null, true));
$midExpired = $candidate;
$midExpired['pay_no'] = 'P2026121421253993456';
$midExpired['plugin_data']['remark'] = '6666';
$midExpired['request_at'] = '2026-12-14 20:05:00';
$midExpired['expire_at'] = '2026-12-14 20:13:00';
try {
    $locator->locate($access([$candidate, $midExpired], '2026-12-14 20:14:00'), $noRemark, '2026-12-14 21:26:43', true, 600);
    $check('兜底保护窗口随付款有效期扩大（600 秒）拒绝', false);
} catch (BusinessException $error) {
    $check('兜底保护窗口随付款有效期扩大（600 秒）拒绝', str_contains($error->getMessage(), '同额订单在保护窗口内'), $error->getMessage());
}
$hitShort = $locator->locate($access([$candidate, $staleBlocker], '2026-12-14 20:14:00'), $noRemark, '2026-12-14 21:26:43', true, 60);
$check('兜底保护窗口随付款有效期缩短（60 秒）放行窗口外旧单', ($hitShort['pay_no'] ?? null) === 'P2026121421253993445', var_export($hitShort['pay_no'] ?? null, true));
$legacy = $noRemark;
$legacy['paid_at'] = null;
$legacyBlocker = $candidate;
$legacyBlocker['pay_no'] = 'P2026121421253993452';
$legacyBlocker['plugin_data']['remark'] = '5555';
$legacyBlocker['request_at'] = '2026-12-14 21:20:00';
$legacyBlocker['expire_at'] = '2026-12-14 21:26:20';
try {
    $locator->locate($access([$candidate, $legacyBlocker], '2026-12-14 21:21:00'), $legacy, '2026-12-14 21:26:43', true);
    $check('兜底无到账时间沿用保守窗口拒绝', false);
} catch (BusinessException $error) {
    $check('兜底无到账时间沿用保守窗口拒绝', str_contains($error->getMessage(), '同额订单在保护窗口内'), $error->getMessage());
}
$legacyFuture = $candidate;
$legacyFuture['pay_no'] = 'P2026121421253993455';
$legacyFuture['plugin_data']['remark'] = '9999';
$legacyFuture['request_at'] = '2026-12-14 21:27:10';
try {
    $locator->locate($access([$legacyFuture], '2026-12-14 21:25:00'), $legacy, '2026-12-14 21:26:43', true);
    $check('兜底无到账时间先收后建单不误配', false);
} catch (BusinessException $error) {
    $check('兜底无到账时间先收后建单不误配', str_contains($error->getMessage(), '候选订单到账时不在付款窗口'), $error->getMessage());
}

// 10. 退款通知经插件入口静默确认：返回空列表，由核心记为忽略而不是拒绝
$secret = $config['sms_forwarder_secret'];
$timestamp = (string) (int) floor(microtime(true) * 1000);
$sign = base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true));
$refundRequest = new think\Request();
$refundRequest->withPost([
    'from' => 'com.tencent.mm',
    'content' => json_encode(
        ['title' => '微信支付', 'msg' => '微信支付：退款到账4.00元'],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    ),
    'timestamp' => $timestamp,
    'sign' => $sign,
]);
$refundResult = $wx->notify(
    $refundRequest,
    ['channel_id' => '4', 'received_at' => date('Y-m-d H:i:s')],
    $access([], '2026-12-14 21:25:00'),
);
$check('退款通知插件返回空列表', $refundResult === [], var_export($refundResult, true));

echo $failed === 0 ? "ALL PASS\n" : 'FAILED ' . $failed . "\n";
exit($failed === 0 ? 0 : 1);
