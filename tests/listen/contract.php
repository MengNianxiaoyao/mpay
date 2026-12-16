<?php

declare(strict_types=1);

/**
 * 监听增强插件的可重复检查：模板回放、拒绝指纹、配置契约与插件发现。
 *
 * 用法（容器内）：docker exec mpay-php php /var/www/html/tests/listen/contract.php
 * 合并上游后先跑本脚本；任何 FAIL 都表示 WechatReceiptPayment / AlipayReceiptPayment
 * 的模板或配置字段已变化，需要先适配再启用通道。
 */

use app\common\payment\AlipayReceiptPlus;
use app\common\payment\WxpayReceiptPlus;
use app\common\sdk\listen\AlipayListenReader;
use app\common\sdk\listen\ListenContract;
use app\common\sdk\listen\ListenFingerprint;
use app\common\sdk\listen\ListenIgnored;
use app\common\sdk\listen\ListenLocator;
use app\common\sdk\listen\WechatListenReader;
use app\model\payment\PayOrder;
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
        $app->make($class, [], true)->init([]);
        $check($class . ' init', true);
    } catch (Throwable $error) {
        $check($class . ' init', false, $error->getMessage());
    }
}

// 8. 退款通知经插件入口静默确认：返回空列表，由核心记为忽略而不是拒绝
$wx = $app->make(WxpayReceiptPlus::class, [], true);
$wx->init([
    'receipt_match_mode' => 'remark',
    'receipt_valid_seconds' => 600,
    'amount_offset_max' => 99,
    'receipt_qrcode_content' => 'https://example.invalid/qr',
    'sms_forwarder_secret' => 'contract-test-secret',
    'sms_forwarder_time_tolerance' => 30,
]);
$timestamp = (string) (int) floor(microtime(true) * 1000);
$sign = base64_encode(hash_hmac('sha256', $timestamp . "\n" . 'contract-test-secret', 'contract-test-secret', true));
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
);
$check('退款通知插件返回空列表', $refundResult === [], var_export($refundResult, true));

// 9. 定位结果按 1.4.0 的数组快照对齐：快照投影与结果转换不再依赖 PayOrder 类型传递
$locator = (new ReflectionClass(ListenLocator::class))->newInstanceWithoutConstructor();
$payModel = new PayOrder([
    'pay_no' => 'P2026121619584500001',
    'pay_amount' => 400,
    'request_at' => '2026-12-16 19:50:00',
    'expire_at' => '2026-12-16 20:00:00',
    'channel_order_no' => null,
    'ext_json' => ['personal_receipt' => [
        'original_amount' => 400,
        'receipt_amount' => 400,
        'match_mode' => 'remark',
        'remark' => '1234',
    ]],
]);
$snapshotMethod = new ReflectionMethod(ListenLocator::class, 'snapshot');
$snapshotMethod->setAccessible(true);
$paySnapshot = $snapshotMethod->invoke($locator, $payModel);
$check(
    '订单快照投影字段',
    ($paySnapshot['pay_no'] ?? null) === 'P2026121619584500001' &&
        ($paySnapshot['order_amount'] ?? null) === 400 &&
        ($paySnapshot['request_at'] ?? null) === '2026-12-16 19:50:00' &&
        ($paySnapshot['ext_json']['personal_receipt']['remark'] ?? null) === '1234',
    var_export($paySnapshot, true),
);
$successResult = $locator->result(
    $paySnapshot,
    [
        'amount' => 400,
        'paid_at' => '2026-12-16 19:58:30',
        'trade_no' => null,
        'remark' => null,
        'pay_type' => 'wxpay',
        'event_key' => 'WXtest',
    ],
    ['from' => 'test'],
    '2026-12-16 19:58:45',
);
$check(
    '定位结果接受快照数组',
    ($successResult['pay_no'] ?? null) === 'P2026121619584500001' &&
        ($successResult['paid_amount'] ?? null) === 400 &&
        ($successResult['paid_at'] ?? null) === '2026-12-16 19:58:30',
    var_export($successResult, true),
);

echo $failed === 0 ? "ALL PASS\n" : 'FAILED ' . $failed . "\n";
exit($failed === 0 ? 0 : 1);
