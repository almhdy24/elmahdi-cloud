<?php

declare(strict_types=1);
namespace App\Cloud;

/**
 * Owner action `provider-test`: one real round trip with a configured provider, so the owner knows it works end to end.
 * Resend: one test email to an address the owner gives (delivery then shows in the Email delivery log when the webhook is set).
 * R2: write a small file under ec/_provider-test/, read it back, compare, delete it (the delete is always attempted).
 * OpenAI / Gemini: one short prompt with a typed model or the model of the first route of that provider.
 * Firebase has its own test (push-test). Validation errors are refused before any call; every attempted call is audited.
 */
final class ProviderTest
{
    public const SERVICES = ['resend', 'r2', 'openai', 'gemini'];

    public function __construct(private Db $db, private Connectors $vault, private ProviderHttp $http) {}

    public function run(array $project, array $in): array
    {
        $service = $in['service'] ?? '';
        Fault::check(is_string($service) && in_array($service, self::SERVICES, true), 'invalid_input');
        $pid = $project['id'];
        // Inputs first, so a typo never reaches the provider.
        if ($service === 'resend') {
            $to = strtolower(Fault::text($in['to'] ?? '', 254, true));
            Fault::check(filter_var($to, FILTER_VALIDATE_EMAIL) !== false, 'invalid_email');
        }
        if ($service === 'openai' || $service === 'gemini') {
            $model = $in['model'] ?? '';
            Fault::check(is_string($model) && ($model === '' || preg_match('/^[A-Za-z0-9._:\/-]{1,80}$/D', $model) === 1), 'invalid_input');
            if ($model === '') $model = (string)($this->db->one('SELECT model FROM ai_routes WHERE pid=? AND provider=? ORDER BY enabled DESC,app,alias LIMIT 1', [$pid, $service])['model'] ?? '');
            Fault::check($model !== '', 'model_required', 422);
        }
        $credential = $this->vault->read($pid, $service);
        $start = microtime(true);
        $result = 'failed';
        try {
            $out = match ($service) {
                'resend' => $this->email($credential, $to),
                'r2' => $this->r2($credential),
                default => $this->ai($service, $credential, $model),
            };
            $result = 'ok';
            return ['service' => $service, 'ok' => true, 'ms' => (int)round((microtime(true) - $start) * 1000)] + $out;
        } finally {
            $this->db->query('INSERT INTO audit(pid,action,created) VALUES(?,?,?)', [$pid, 'provider-test:'.$service.':'.$result, time()]);
        }
    }

    private function email(array $c, string $to): array
    {
        $id = (new ResendAdapter($this->http, $c['secret']))->deliver($c['from'], $to, 'Elmahdi Cloud provider test',
            "This is a test email from the Elmahdi Cloud console, sent at ".gmdate('Y-m-d H:i')." UTC.\n"
            ."If you received it, Resend works for this environment.", 'provider-test-'.bin2hex(random_bytes(8)));
        return ['message_id' => $id, 'to' => $to];
    }

    private function r2(array $c): array
    {
        $url = 'https://'.$c['account'].'.r2.cloudflarestorage.com/'.$c['bucket'].'/ec/_provider-test/'.bin2hex(random_bytes(8)).'.txt';
        $body = 'Elmahdi Cloud R2 test '.gmdate('c');
        $headers = fn(string $b) => ['x-amz-content-sha256: '.hash('sha256', $b), 'Content-Type: text/plain'];
        $deleted = false;
        try {
            $this->http->send($url, 'PUT', $body, $headers($body), $c['secret']);
            $read = $this->http->send($url, 'GET', '', $headers(''), $c['secret']);
            Fault::check($read === $body, 'provider_response', 502);
        } finally {
            $this->http->send($url, 'DELETE', '', $headers(''), $c['secret']);
            $deleted = true;
        }
        return ['bytes' => strlen($body), 'read_back' => true, 'deleted' => $deleted];
    }

    private function ai(string $service, array $c, string $model): array
    {
        $openai = $service === 'openai';
        $base = $openai ? 'https://api.openai.com/v1/' : 'https://generativelanguage.googleapis.com/v1beta/openai/';
        $payload = ['model' => $model, 'messages' => [['role' => 'user', 'content' => 'Reply with the single word OK.']],
            ($openai ? 'max_completion_tokens' : 'max_tokens') => 16];
        if ($openai) $payload['store'] = false;
        $r = $this->http->json($base.'chat/completions', $c['secret'], $payload);
        $text = $r['choices'][0]['message']['content'] ?? null;
        Fault::check(is_string($text), 'provider_response', 502);
        return ['model' => $model, 'reply' => mb_substr(trim($text), 0, 200), 'input_tokens' => (int)($r['usage']['prompt_tokens'] ?? 0), 'output_tokens' => (int)($r['usage']['completion_tokens'] ?? 0)];
    }
}
