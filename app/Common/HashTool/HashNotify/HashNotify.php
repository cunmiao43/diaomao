<?php

namespace App\Common\HashTool\HashNotify;

use App\Common\HashTool\HashMQ\Producer\BetHashProducer;
use App\Common\HashTool\HashMQ\Producer\MonitorProducer;
use Hyperf\Amqp\Producer;
use function Hyperf\Coroutine\go;

class HashNotify
{

    /**
     * @param $data
     * @param string $type
     * @return void
     */
    public static function notifyHash($data, string $type='bet'): void
    {
        go(function ()use($data,$type){
            try {
                logger()->info('投递到mq-01',$data);
                $exchange      = env('AMQP_HASH_EXCHANGE_NAME');
                $routeKey      = env('AMQP_HASH_ROUTING_KEY');
                logger()->info('投递到mq-02',[
                    'data'=>$data,
                    'exchange'=>$exchange,
                    'routeKey'=>$routeKey,
                ]);
                if($type=='bet') {
                    try {
                        $single = $data[count($data) - 1] ?? null;
                        redis()->set('bet_last_' . $single['table_code'],json_encode( [
                            'last_time'=>$single['created_at'],
                            'round_id'=>$single['round_id'],
                        ]),90);
                    }catch (\Exception |\Throwable $e){
                    }
                }
                $data['notice_type']=$type;
                $producerNotify= new BetHashProducer($data);
                $producerNotify->setExchange($exchange);
                $producerNotify->setRoutingKey($routeKey);
                $producerResult=container()->get(Producer::class)->produce($producerNotify);
                logger()->info('投递到mq-03',[
                    'data'=>$data,
                    'exchange'=>$exchange,
                    'routeKey'=>$routeKey,
                    'producerResult'=>$producerResult,
                ]);
            }catch (\Exception $e){
                logger()->error('notifyHashProducer',[
                    'data'=>$data,
                    'exception'=>$e->getMessage(),
                    'file'=>$e->getFile(),
                    'line'=>$e->getLine(),
                ]);
            }
        });
    }

    /**
     * @param array $data
     * @return void
     */
    public static function notifyMonitor(array $data): void
    {
        go(function () use ($data) {
            try {
                logger()->info('投递monitor到mq-01', $data);
                $exchange = env('AMQP_MONITOR_EXCHANGE_NAME');
                $routeKey = env('AMQP_MONITOR_ROUTING_KEY');
                logger()->info('投递monitor到mq-02', [
                    'data' => $data,
                    'exchange' => $exchange,
                    'routeKey' => $routeKey,
                ]);
                $producerNotify = new MonitorProducer($data);
                $producerNotify->setExchange($exchange);
                $producerNotify->setRoutingKey($routeKey);
                $producerResult = container()->get(Producer::class)->produce($producerNotify);
                logger()->info('投递monitor到mq-03', [
                    'data' => $data,
                    'exchange' => $exchange,
                    'routeKey' => $routeKey,
                    'producerResult' => $producerResult,
                ]);
            } catch (\Throwable $e) {
                logger()->error('MonitorProducer', [
                    'data' => $data,
                    'exception' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTrace(),
                ]);
            }
        });
    }

}