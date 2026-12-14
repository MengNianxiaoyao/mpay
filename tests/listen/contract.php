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

/** 生成一条公众号消息信封；首行为 topline，其余为 lines。 */
$envelope = static function (string $account, string $title, array $rows, int $time): array {
    $topline = '<topline><key><word><![CDATA[' . $rows[0][0] . ']]></word></key>'
        . '<value><word><![CDATA[' . $rows[0][1] . ']]></word></value></topline>';
    $lines = '';
    foreach (array_slice($rows, 1) as $row) {
        $lines .= '<line><key><word><![CDATA[' . $row[0] . ']]></word></key>'
            . '<value><word><![CDATA[' . $row[1] . ']]></word></value></line>';
    }
    $xml = '<msg><fromusername><![CDATA[' . $account . ']]></fromusername>'
        . '<appinfo><appname><![CDATA[微信收款助手]]></appname></appinfo>'
        . '<appmsg><title><![CDATA[' . $title . ']]></title><mmreader>'
        . '<category><name><![CDATA[微信收款助手]]></name></category>'
        . '<publisher><username><![CDATA[' . $account . ']]></username></publisher>'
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
    $check('手机退款拒绝', false);
} catch (ReceiptMessageException $error) {
    $check('手机退款拒绝', $error->reasonCode === 'unsupported_message', $error->reasonCode);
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
$check(
    '微信增强配置透传',
    $factory->definition('wxpay_receipt_plus')->configSchema === $factory->definition('wxpay_receipt')->configSchema,
);
$check(
    '支付宝增强配置透传',
    $factory->definition('alipay_receipt_plus')->configSchema === $factory->definition('alipay_receipt')->configSchema,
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

echo $failed === 0 ? "ALL PASS\n" : 'FAILED ' . $failed . "\n";
exit($failed === 0 ? 0 : 1);
