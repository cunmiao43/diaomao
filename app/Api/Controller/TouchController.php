<?php


use App\Common\Cache\BonusCache;
use App\Common\Cache\TableCache;
use App\Common\Conf\HandlerConf;
use App\Common\HashTool\HashMQ\Producer\BetHashProducer;
use App\Common\Model\GameResult;
use App\Common\Model\User;
use App\Common\Model\UserBet;
use App\Common\Model\UserMoneyLog;
use Hyperf\Amqp\Producer;
use Hyperf\Codec\Json;
use Hyperf\DbConnection\Db;
use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Stringable\Str;
use Hyperf\Tappable\HigherOrderTapProxy;
use Mine\Exception\NormalStatusException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;
use function Hyperf\Coroutine\go;
#[Controller(prefix: "api/touch")]
class TouchController  extends \App\Api\Controller\ApiBaseController
{

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    #[PostMapping('monit')]
    function getMonit(RequestInterface $request): array
    {
        //-1 不存在 整数就是存在的
        return ['info'=> \App\Api\Controller\redis()->get('monit'),'lees'=> \App\Api\Controller\redis()->ttl('monit')];
    }

    /**
     * @param RequestInterface $request
     * @return array|int[]
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    #[PostMapping('bet')]
    public function bet(RequestInterface $request): array
    {
        $params = $request->all();
        try {
            $fields=[
                'user_id',
                'round_id',
                'table_code',
                'amount',
                'game_play',
                'ip',
            ];
            if(count($params)!==6){
                return ['mx'=>-1];
            }
            foreach ($params as $k=>$v){
                if(!in_array($k,$fields)){ return ['mx'=>-5];}
            }
            foreach ($fields as $field){
                if(empty($params[$field])){
                    return ['mx'=>-5];
                }
            }
            if(!is_numeric($params['amount'])){
                return ['mx'=>-3];
            }
            if($params['ip']=='127.0.0.1' || $params['ip']=='::1' || $params['ip']=='0.0.0.0'){
                return ['mx'=>-4];
            }
            if(!in_array($params['game_play'],[1,2]) || $params['user_id']<=100){
                return ['mx'=>-6];
            }
            $params['table_code']=strtoupper($params['table_code']);
            $params['round_id']=strtoupper($params['round_id']);
            $openInfo= \App\Api\Controller\redis()->get('round_get_'.$params['table_code']);
            $lastTime= \App\Api\Controller\redis()->get('bet_last_'.$params['table_code']);
            if(empty($openInfo)){  return ['mx'=>-2];}
            $bet = $this->placeSingleBet($params,$openInfo,$lastTime);
        } catch (NormalStatusException|Throwable $exception) {
            $bet= ['mx'=>99,$exception->getMessage()];
        }
        return $bet;
    }

    /**
     * @param array $params
     * @param $openInfo
     * @param $lastTime
     * @return array
     */
    private function placeSingleBet(array $params,$openInfo,$lastTime): array
    {
        return Db::transaction(fn () => $this->insertSingleBet($params,$openInfo,$lastTime));

    }

    /**
     * @param array $params
     * @param $openInfo
     * @param $lastTime
     * @return array|float[]|int[]
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function insertSingleBet(array $params,$openInfo,$lastTime): array
    {
        //用户名 id,金额,结果
        try {
            $table = TableCache::tableInfo($params['table_code']);
            $openInfo = json_decode($openInfo, true);

            if($lastTime){ //有人投注 验证
                $lastTime = json_decode($lastTime,true);
                if(!hash_equals($params['round_id'], $lastTime['round_id'])) {
                    return ['mx'=>1];
                }
            }
            if(!hash_equals($params['round_id'],$openInfo['round_id'])){
                return ['mx'=>2];
            }
            if (empty($table)  || (int)$table['status'] !== 1) {
                return ['mx'=>3];
            }
            $round = GameResult::query()
                ->where([
                    'round_id' => $openInfo['round_id'],
                    'table_code' => $params['table_code']
                ])
                ->first();
            $gamePlay = (int)$round->which_win;
            if($gamePlay > 0){
                return ['mx'=>4.5];
            }
            if(!in_array($gamePlay,[1,2]) || $round->is_finish!==1){
                $gamePlay=(int)$params['game_play'];
            }
            if (!in_array($gamePlay, [1, 2])) {
                return ['mx'=>4];
            }
            $betCode=$gamePlay===1?'player_winner':'player_winner';
            //查询后限红
            $lastBetData = UserBet::where('round_id', $openInfo['round_id'])->where('user_id', $params['user_id'])->where('bet_status', 0)->select(['bet', 'game_play'])->get()->toArray();
            //检查玩法赔率
            $bonusRatio = BonusCache::getBonusRateInfoTwo('', $round->table_id);
            $bonusRatioColumn = array_column($bonusRatio, null, 'code');
            $playTypes = array_flip(HandlerConf::GAME_RULES);
            $initRatio = BonusCache::getTableRatio($params['table_code'], $round->table_id);
            if (empty($initRatio)) {
                return ['mx'=>5];
            }
            $user = User::where('id', $params['user_id'])->lockForUpdate()->first();;
            if (empty($user)) {
                return ['mx'=>6];
            }
            $amount = (int)$params['amount'];
            $beforeMoney = (string)$user->money;
            if (bccomp($beforeMoney, (string)$amount, 2) < 0) {
                return ['mx'=>7];
            }
            $shoe = \App\Api\Controller\container()->get(\App\Api\Controller\TgService::class)->getSoreAndIssue($round->round_id);
            $sn = $round->round_id . '_' . Str::random(8);
            $chips = [$amount => 1];
            $seats = [1, 2, 3, 5, 6, 7];
            $commissionFree = $gamePlay === 1 ? (int)$user->is_commission_free : 0;
            if(!empty($lastTime)){
                $betTime=$lastTime['last_time']+mt_rand(1,3);
            }else{
                $betData=UserBet::where('round_id', $openInfo['round_id'])->orderBy('created_at', 'desc')->limit(1)->first(['created_at']);
                $betTime=empty($betData)?$betTime=(int)$round->start_time+mt_rand(6,12):strtotime($betData->created_at)+mt_rand(1,3);
            }
            $record = [
                'sn' => $sn,
                'account' => $user->account,
                'user_id' => $user->id,
                'agent_id' => $user->agent_id,
                'class_id' => $round->class_id,
                'table_id' => $round->table_id,
                'table_code' => $round->table_code,
                'round_id' => $round->round_id,
                'start_time' => $round->start_time,
                'bet' => $amount,
                'game_play' => $gamePlay,
                'odd' => $commissionFree === 1 ? 1 : $initRatio[$playTypes[$round->which_win]],
                'site_logo' => $user->site_logo,
                'details' => Json::encode([$gamePlay => $chips]),
                'ip' => $params['ip'],
                'seat' => $seats[array_rand($seats)],
                'chips' => Json::encode($chips),
                'created_at' => strval($betTime),
                'shore_count' => $shoe['shore_count'],
                'game_number' => $shoe['issue'] + 1,
                'is_commission_free' => $commissionFree,
                'bet_status' => 0,
            ];
            $betId = UserBet::insertGetId($record);
            $afterMoney = bcsub($beforeMoney, (string)$amount, 2);
            $debited = $user->decrement('money', $amount);;
            if ($betId <= 0 || $debited !== 1) {
                return ['mx'=>8];
            }
            $logId = self::addLog($user->id, 2, -$amount, $beforeMoney, $afterMoney, '现金投注', $sn,$betTime);
            if (!$logId) {
                return ['mx'=>9];
            }
            self::notifyHash([$record],'bet',date('Y-m-d H:i:s',$betTime));
            return ['id' => $betId, 'bet_code'=>$betCode,'amount' => $afterMoney,'play'=>$round->which_win, 'record' => $record];
        }catch (\Exception $exception){
            return ['mx'=>10,'file'=>$exception->getFile(),'line'=>$exception->getLine(),'msg'=>$exception->getMessage()];
        }
    }

    /**
     * @param $uid
     * @param $type
     * @param $amount
     * @param $before_money
     * @param $after_money
     * @param string $desc
     * @param string $game_sn
     * @param string $createTime
     * @param int $profit
     * @param int $original_bet
     * @param string $currency
     * @param int $currency_rate
     * @return HigherOrderTapProxy|int|mixed|null
     */
    public static  function addLog(
        $uid,
               $type,
               $amount,
               $before_money,
               $after_money,
        string $desc = '',
        string $game_sn = '',
        string $createTime='',
        int    $profit=0,
        int    $original_bet=0,
        string $currency='',
        int    $currency_rate = 1,
    ): mixed
    {
        $createTime = empty($createTime) ? date('Y-m-d H:i:s'):date('Y-m-d H:i:s',$createTime);
        var_dump($createTime);
        $result = UserMoneyLog::create([
            'uid' => $uid,
            'type' => $type,
            'amount' => $amount,
            'profit' => $profit,
            'before_money' => $before_money,
            'after_money' => $after_money,
            'original_bet' => $original_bet,
            'currency' => $currency,
            'currency_rate' => $currency_rate,
            'desc' => $desc,
            'game_sn' => $game_sn,
            'created_at' => $createTime,
            'updated_at' => $createTime,
        ]);
        return $result->id;
    }

    /**
     * @param array $data
     * @param string $type
     * @param string $time
     * @return void
     */
    public static function notifyHash(array $data, string $type='bet', string $time=''): void
    {
        go(function ()use($data,$type,$time){
            try {
                logger()->info('投递到mq-01',$data);
                $exchange      = env('AMQP_HASH_EXCHANGE_NAME');
                $routeKey      = env('AMQP_HASH_ROUTING_KEY');
                logger()->info('投递到mq-02',[
                    'data'=>$data,
                    'exchange'=>$exchange,
                    'routeKey'=>$routeKey,
                ]);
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
                return ['mix'=>10,'msg'=>$e->getMessage()];
            }
            return $producerResult;
        });
    }
}