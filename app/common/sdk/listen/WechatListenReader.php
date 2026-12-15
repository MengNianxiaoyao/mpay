<?php

declare(strict_types=1);

namespace app\common\sdk\listen;

use app\common\sdk\wechat\WechatMessageXml;
use app\common\util\Money;
use app\exception\ReceiptMessageException;
use DateTimeImmutable;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use JsonException;

/**
 * 微信监听消息的识别规则表：手机通知按正文模板，PC 通知按公众号与标题模板。
 * 与 wxpay_receipt 的差异只有两点：公众号模板的金额写法与入账账户不绑定「收款店铺」字段，
 * 以及新增模板时只加一条规则，不改订单匹配与资金分配。
 */
final class WechatListenReader
{
    public const PAY_ACCOUNT = 'gh_3dfda90e39d6';
    public const RECEIPT_ACCOUNT = 'gh_f0a92aa7146c';

    /** 手机通知允许的来源；PC 转发使用公众号原始 ID。 */
    public const SOURCES = [self::PAY_ACCOUNT, self::RECEIPT_ACCOUNT, 'com.tencent.mm'];

    public const PHONE_TITLES = ['微信支付', '微信收款助手', '微信收款商业版'];

    /** 公众号标题模板；金额写法同时接受 ¥ 前缀与「元」后缀，入账账户按模板校验。 */
    private const PC_TEMPLATES = [
        [
            'account' => self::PAY_ACCOUNT,
            'prefix' => '二维码赞赏到账',
            'title' => '/^二维码赞赏到账[¥￥]\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|)$/u',
            'remark' => '付款方备注',
            'paid_at' => '到账时间',
            'require' => null,
        ],
        [
            'account' => self::PAY_ACCOUNT,
            'prefix' => '个人收款码到账',
            'title' => '/^个人收款码到账[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|)$/u',
            'remark' => '付款方备注',
            'paid_at' => null,
            'require' => ['field' => '备注', 'words' => ['收款成功'], 'destinations' => ['零钱']],
        ],
        [
            'account' => self::RECEIPT_ACCOUNT,
            'prefix' => '[店员消息]',
            'title' => '/^\[店员消息\]收款到账[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|)$/u',
            'remark' => '备注',
            'paid_at' => null,
            // 已确认真实店员消息只入经营账户；入零钱的说明不作为店员到账。
            'require' => ['field' => '说明', 'words' => ['已存入'], 'destinations' => ['经营账户']],
        ],
        [
            'account' => self::RECEIPT_ACCOUNT,
            'prefix' => '微信支付收款',
            'title' => '/^微信支付收款[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|)$/u',
            'remark' => '付款方备注',
            'paid_at' => null,
            'require' => ['field' => '备注', 'words' => ['收款成功'], 'destinations' => ['经营账户']],
        ],
    ];

    public function __construct(private readonly WechatMessageXml $xml) {}

    /**
     * 手机通知：标题决定是否平台模板，正文取本次金额之前的动作判断收支。
     *
     * @param array<string,mixed> $content 已解密的通知正文
     * @return array{pay_type:string,event_key:string,trade_no:null,amount:int,paid_at:?string,remark:?string}
     * @throws ReceiptMessageException 来源、模板或金额不属于可识别收款
     */
    public function phone(array $content, string $from, int $timestamp, string $channelId): array
    {
        $title = $content['title'] ?? null;
        $text = $content['msg'] ?? null;
        if (!in_array($title, self::PHONE_TITLES, true) || !is_string($text)) {
            throw new ReceiptMessageException('unsupported_message');
        }
        if (
            !preg_match(
                '/(?:二维码赞赏到账|收款到账|成功收款|收款|到账|付款)\s*[¥￥]?\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|$)/u',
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
        $remark = $this->remark($text);
        $reference = 'SF' .
            substr(hash('sha256', $channelId . '|' . $from . '|' . $timestamp . '|' . $content['msg']), 0, 30);
        return $this->record($reference, $this->cents($amount[1][0]), null, $remark);
    }

    /**
     * PC 通知：先核对公众号、方向与消息游标，再按标题模板取值。
     *
     * @param array<string,mixed> $payload content 内的事件信封
     * @return array{pay_type:string,event_key:string,trade_no:null,amount:int,paid_at:?string,remark:?string}
     * @throws ReceiptMessageException 信封、模板、金额或游标不符合合同
     */
    public function pc(string $account, array $payload, string $channelId, int $now): array
    {
        $message = $payload['message'] ?? [];
        if (
            ($payload['event'] ?? null) !== 'wxtool.officialAccount.message' ||
            ($payload['account']['username'] ?? null) !== $account ||
            ($message['username'] ?? null) !== $account ||
            ($message['senderUsername'] ?? null) !== $account ||
            ($message['source'] ?? null) !== 'message' ||
            ($message['isFallback'] ?? false) !== false ||
            ($message['direction'] ?? null) !== 'incoming' ||
            !is_int($message['createTime'] ?? null) ||
            $message['createTime'] < 1 ||
            $message['createTime'] > $now + 300 ||
            !is_string($message['content'] ?? null)
        ) {
            throw new ReceiptMessageException('invalid_message');
        }
        $root = $this->xml->parse($message['content']);
        $xpath = new DOMXPath($root->ownerDocument);
        $read = static function (string $path, ?DOMNode $node = null) use ($xpath): string {
            $found = $xpath->query($path, $node);
            if ($found === false || $found->length !== 1) {
                throw new ReceiptMessageException('invalid_message');
            }
            return trim($found->item(0)->textContent);
        };
        if ($read('/msg/fromusername') !== $account) {
            throw new ReceiptMessageException('source_mismatch');
        }
        $title = $read('/msg/appmsg/title');
        // 模板说明文本不参与判定，缺省也接受；便于用精简后的入库证据复现问题。
        $des = $xpath->query('/msg/appmsg/des');
        if ($des === false || $des->length > 1) {
            throw new ReceiptMessageException('invalid_message');
        }
        $fields = $this->fields($xpath, $read);
        // 店员消息的退款、提现发起/成功通知与收款同源，标题即可判定非收款，静默忽略。
        if ($this->looksRefund($title)) {
            throw new ListenIgnored('refund_notice');
        }
        $template = $this->template($account, $title);
        $this->assertTemplate($template, $fields);
        if (
            !preg_match($template['title'], $title, $titleMoney) ||
            !preg_match(
                '/^[¥￥]\s*([0-9]+(?:\.[0-9]{1,2})?)\s*(?:元|)$/u',
                $fields['收款金额'] ?? '',
                $fieldMoney,
            )
        ) {
            throw new ReceiptMessageException('unsupported_message');
        }
        $cents = $this->cents($titleMoney[1]);
        if ($cents !== $this->cents($fieldMoney[1])) {
            throw new ReceiptMessageException('unsupported_message');
        }
        if ($template['paid_at'] !== null) {
            $timestamp = $this->fieldTime($fields[$template['paid_at']] ?? '');
        } else {
            // 店员消息等模板取公众号消息 pub_time 作为到账时间，缺失时才回退外层 createTime。
            $timestamp = $this->publishedAt($xpath, $now) ?? $message['createTime'];
        }
        $key = $payload['delivery']['messageKey'] ?? '';
        $parts = is_string($key) ? explode(':', $key) : [];
        if (
            count($parts) !== 5 ||
            !ctype_digit($parts[0]) ||
            (int) $parts[0] < 1 ||
            $parts[1] !== $account ||
            !ctype_digit($parts[2]) ||
            $parts[2] !== (string) ($message['sortSeq'] ?? '') ||
            $parts[3] !== (string) $message['createTime'] ||
            !ctype_digit($parts[4]) ||
            $parts[4] !== (string) ($message['localId'] ?? '')
        ) {
            throw new ReceiptMessageException('invalid_message');
        }
        $reference = 'WX' . substr(hash('sha256', $channelId . '|' . $key), 0, 40);
        $remark = $fields[$template['remark']] ?? null;
        return $this->record($reference, $cents, $timestamp, $remark === '' ? null : $remark);
    }

    /** 明细里的到账时间（赞赏模板）：严格格式 Y-m-d H:i:s。 */
    private function fieldTime(string $value): int
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new ReceiptMessageException('invalid_message');
        }
        return $date->getTimestamp();
    }

    /** 公众号消息的到账/发布时间：item 与 template_header 的 pub_time（秒级），缺省返回 null。 */
    private function publishedAt(DOMXPath $xpath, int $now): ?int
    {
        foreach (
            ['/msg/appmsg/mmreader/item/pub_time', '/msg/appmsg/mmreader/template_header/pub_time']
            as $path
        ) {
            $found = $xpath->query($path);
            if ($found === false || $found->length === 0) {
                continue;
            }
            if ($found->length !== 1) {
                throw new ReceiptMessageException('invalid_message');
            }
            $raw = trim($found->item(0)->textContent);
            if ($raw === '') {
                continue;
            }
            if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > $now + 300) {
                throw new ReceiptMessageException('invalid_message');
            }
            return (int) $raw;
        }
        return null;
    }

    /** 拒绝原因字段名列表，不参与判定。 */
    public function pcFields(array $payload): array
    {
        $xml = $payload['message']['content'] ?? null;
        if (!is_string($xml)) {
            return [];
        }
        try {
            $root = $this->xml->parse($xml);
        } catch (\Throwable) {
            return [];
        }
        $xpath = new DOMXPath($root->ownerDocument);
        $rows = $xpath->query(
            '/msg/appmsg/mmreader/template_detail/line_content/topline | /msg/appmsg/mmreader/template_detail/line_content/lines/line',
        );
        $keys = [];
        if ($rows !== false) {
            foreach ($rows as $row) {
                $found = $xpath->query('./key/word', $row);
                $word = $found === false ? null : $found->item(0);
                $key = $word === null ? '' : trim((string) $word->textContent);
                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }
        $found = $xpath->query('/msg/appmsg/title');
        $title = $found === false ? null : $found->item(0);
        return [$title === null ? '' : trim((string) $title->textContent), $keys];
    }

    /**
     * @param array<string,mixed> $template
     * @param array<string,string> $fields
     */
    private function assertTemplate(array $template, array $fields): void
    {
        $require = $template['require'];
        if ($require === null) {
            return;
        }
        $value = $fields[$require['field']] ?? '';
        foreach ($require['words'] as $word) {
            if (!str_contains($value, $word)) {
                throw new ReceiptMessageException('unsupported_message');
            }
        }
        foreach ($require['destinations'] ?? [] as $destination) {
            if (str_contains($value, $destination)) {
                return;
            }
        }
        if (($require['destinations'] ?? []) !== []) {
            throw new ReceiptMessageException('unsupported_message');
        }
    }

    /** @return array<string,mixed> */
    private function template(string $account, string $title): array
    {
        foreach (self::PC_TEMPLATES as $template) {
            if ($template['account'] === $account && str_starts_with($title, $template['prefix'])) {
                return $template;
            }
        }
        // 店员消息的退款、提现、转出、支出通知与收款模板同源；已认证但不属于收款，直接忽略。
        if ($this->looksRefund($title)) {
            throw new ListenIgnored('refund_notice');
        }
        throw new ReceiptMessageException('unsupported_message');
    }

    /** 退款、退回、提现、转出、支出类文案：可确认不是到账收款。 */
    private function looksRefund(string $text): bool
    {
        return preg_match('/(?:退款|退回|退还|提现|转出|支出)/u', $text) === 1;
    }

    /**
     * @param callable(string,?DOMNode):string $read
     * @return array<string,string>
     */
    private function fields(DOMXPath $xpath, callable $read): array
    {
        $rows = $xpath->query(
            '/msg/appmsg/mmreader/template_detail/line_content/topline | /msg/appmsg/mmreader/template_detail/line_content/lines/line',
        );
        if ($rows === false || $rows->length === 0) {
            throw new ReceiptMessageException('invalid_message');
        }
        $fields = [];
        foreach ($rows as $row) {
            $key = $read('./key/word', $row);
            if ($key === '' || isset($fields[$key])) {
                throw new ReceiptMessageException('invalid_message');
            }
            $fields[$key] = $read('./value/word', $row);
        }
        return $fields;
    }

    /** 只判断本次金额之前的动作，不扫描后面的备注。 */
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
                '/(?:你|您)(?:已经|已)?(?:向|给)[^:：，,。；;\r\n]*$|(?:你|您)(?:已经|已)?$/u',
                $prefix,
            ) === 1;
    }

    private function remark(string $text): ?string
    {
        return preg_match('/(?:备注|留言|附言|付款备注|收款备注)[:：\s]*([0-9]{4})/u', $text, $code)
            ? $code[1]
            : null;
    }

    private function cents(string $value): int
    {
        try {
            return Money::parse($value);
        } catch (InvalidArgumentException) {
            throw new ReceiptMessageException('invalid_message');
        }
    }

    /**
     * @return array{pay_type:string,event_key:string,trade_no:null,amount:int,paid_at:?string,remark:?string}
     */
    private function record(string $reference, int $amount, ?int $timestamp, ?string $remark): array
    {
        return [
            'pay_type' => 'wxpay',
            'event_key' => $reference,
            'trade_no' => null,
            'amount' => $amount,
            'paid_at' => $timestamp === null ? null : date('Y-m-d H:i:s', $timestamp),
            'remark' => $remark,
        ];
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
        $title = is_string($decoded['title'] ?? null) ? $decoded['title'] : null;
        $msg = is_string($decoded['msg'] ?? null) ? $decoded['msg'] : null;
        return [$title, $msg];
    }
}
