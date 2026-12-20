<?php

declare(strict_types=1);
namespace App\Cloud;

final class Ai
{
    public function __construct(private Db $db,private Connectors $vault,private ProviderHttp $http) {}

    public static function save(Db $db,string $pid,string $app,array $in): void
    {
        $alias=Fault::slug($in['alias']??'');
        $provider=$in['provider']??'';
        $model=Fault::text($in['model']??'',96);
        Fault::check(in_array($provider,Connectors::AI,true) && preg_match('/^[a-zA-Z0-9._:-]+$/D',$model)
            && is_bool($in['enabled']??null),'invalid_model');
        Fault::check($db->one('SELECT count(*) n FROM ai_routes WHERE pid=? AND app=? AND alias<>?',[$pid,$app,$alias])['n']<10,'route_limit');
        $db->query('INSERT INTO ai_routes VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT(pid,app,alias) DO UPDATE SET provider=excluded.provider,model=excluded.model,
            price_in=excluded.price_in,price_out=excluded.price_out,max_output=excluded.max_output,enabled=excluded.enabled',
            [$pid,$app,$alias,$provider,$model,Platform::number($in,'price_in',1,1000000),
             Platform::number($in,'price_out',1,1000000),Platform::number($in,'max_output',1,2048),(int)$in['enabled']]);
    }

    // Prices in cents per million tokens. Cost in integer micro-USD, rounded up.
    private static function cost(array $route,int $input,int $output): int
    {
        return intdiv($route['price_in']*$input+$route['price_out']*$output+99,100);
    }

    public function generate(array $app,array $in): array
    {
        Fault::check(!array_diff(array_keys($in),['route','prompt']),'invalid_prompt');
        $alias=Fault::slug($in['route']??'');
        $prompt=Fault::text($in['prompt']??'',8000);
        Fault::check(strlen($prompt)<=12000,'too_large',413);
        $route=$this->db->one('SELECT * FROM ai_routes WHERE pid=? AND app=? AND alias=? AND enabled=1',
            [$app['pid'],$app['slug'],$alias]);
        Fault::check($route,'unknown_route',404);
        $provider=$route['provider'];
        $credential=$this->vault->read($app['pid'],$provider);
        $openai=$provider==='openai';
        $base=$openai?'https://api.openai.com/v1/':'https://generativelanguage.googleapis.com/v1beta/openai/';
        $payload=['model'=>$route['model'],'messages'=>[['role'=>'user','content'=>$prompt]],
            ($openai?'max_completion_tokens':'max_tokens')=>$route['max_output']];
        if ($openai) $payload['store']=false;
        $reserve=self::cost($route,strlen($prompt)+128,$route['max_output']);
        $meter=new Meter($this->db,$app);
        $meter->reserve('ai',$app['ai_daily'],$reserve,$alias);
        try {
            $result=$this->http->json($base.'chat/completions',$credential['secret'],$payload);
            $text=$result['choices'][0]['message']['content']??null;
            $input=$result['usage']['prompt_tokens']??null;
            $output=$result['usage']['completion_tokens']??null;
            Fault::check(is_string($text) && is_int($input) && is_int($output)
                && $input>=0 && $input<=10000000 && $output>=0 && $output<=10000000,'provider_response',502);
            $cost=self::cost($route,$input,$output);
        } catch (\Throwable $e) {
            // Timeout or missing usage could still be billable: keep the reservation. A definite 4xx from the provider (bad key,
            // bad model, rate limit) was never billed, so give the reservation back instead of draining the budget on a misconfiguration.
            $status=$e instanceof Fault ? (int)($e->details['provider_status'] ?? 0) : 0;
            $meter->finish('ai',true,0,0,$status>=400 && $status<500 && $status!==408 ? -$reserve : 0,$alias);
            throw $e;
        }
        $meter->finish('ai',false,$input,$output,$cost-$reserve,$alias);
        return ['route'=>$alias,'text'=>$text,'input_tokens'=>$input,'output_tokens'=>$output,'estimated_micro_usd'=>$cost];
    }
}
