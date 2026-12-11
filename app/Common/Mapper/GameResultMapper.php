<?php

namespace Mapper;

use App\Api\Service\WebWsService;
use App\Common\Cache\BonusCache;
use App\Common\Cache\ChangeShoeCache;
use App\Common\Cache\GoodNoticeCache;
use App\Common\Cache\MemoryCache;
use App\Common\Cache\RobotCache;
use App\Common\Cache\TableCache;
use App\Common\Cache\WebWsCache;
use App\Common\Conf\HandlerConf;
use App\Common\Event\BlackCardOutEvent;
use App\Common\Event\ChangeShoeEvent;
use App\Common\Event\CloseTableNotifyEvent;
use App\Common\Event\LotteryBonusEvent;
use App\Common\Event\LotteryNoBonusEvent;
use App\Common\Event\LotteryRefundBonusEvent;
use App\Common\Event\OpenTableNotifyEvent;
use App\Common\Event\PushEvent;
use App\Common\Event\TableErrorEvent;
use App\Common\Model\GameResult;
use App\Common\Model\Table;
use App\Common\Model\UserBet;
use App\Common\QIanJinHui\Cache\QianJinHuiCache;
use App\Common\Rabbit\Producer\PokerBetLogProducer;
use App\Common\Service\BaseService;
use App\Common\Service\GameResultService;
use App\Common\Service\RobotService;
use App\Common\Utils\Helper;
use App\Common\Utils\NotifyProxy;
use App\Common\Utils\Time;
use App\Conf\CommonConf;
use App\Model\KkGameResult;
use App\Model\KkTable;
use App\Model\RobotBet;
use App\Model\TableErr;
use App\Protocol\Poker\PokerInfo;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use hg\apidoc\utils\Cache;
use Hyperf\Amqp\Producer;
use Hyperf\Codec\Json;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Coroutine\Parallel;
use Hyperf\DbConnection\Db;
use Mine\Abstracts\AbstractMapper;
use Mine\Helper\Str;
use mysql_xdevapi\SqlStatementResult;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use Swoole\Timer;
use Throwable;
use function App\Common\Mapper\console;
use function App\Common\Mapper\container;
use function App\Common\Mapper\event;
use function App\Common\Mapper\redis;
use function Hyperf\Coroutine\go;
use function PHPStan\dumpType;
use Hyperf\Database\Model\Builder;

class GameResultMapper extends AbstractMapper
{


    const  MONTHS = [
        1 => 'A',
        2 => 'B',
        3 => 'C',
        4 => 'D',
        5 => 'E',
        6 => 'F',
        7 => 'G',
        8 => 'H',
        9 => 'I',
        10 => 'J',
        11 => 'K',
        12 => 'L',
    ];

    const ALL_NUMBER = 2880;

    const TODAY_FIRST_NUMBER = '0001';

    const DEFAULT_NUMBER = 1;

    const OPEN_LOTTERY = 50;

    /**
     * @var KkGameResult
     */
    public $model;

    public function assignModel(): void
    {
        $this->model = KkGameResult::class;
    }

    public function GenerateTableNumber(): void
    {
        $tableData = KkTable::where('status','<>',0)->get(['id', 'code', 'class_id']);
        if (empty($tableData)) return;
        $tableData = $tableData->toArray();
        $checkData = $this->checkAlreadyGenerate($tableData);
        foreach ($tableData as $tableCode) {
            if (!$checkData[$tableCode['code']]) {
                $code=$tableCode['code'];
                go(function ()use($code,$tableCode){ //协程生成减少时间差
                    $this->generateNumber($code, $tableCode);
                });
            }
        }
    }



    public function checkAlreadyGenerate($data): array
    {
        $year = date('y');
        $month = date('n');
        $day = date('d');
        $result = [];
        foreach ($data as $value) {
            $code = $value['code'];
            $number = $code . $year . self::MONTHS[$month] . str_pad($day, 2, '0', STR_PAD_LEFT) . self::TODAY_FIRST_NUMBER;
            $result[$code] = $this->model::where([
                'class_id' => $value['class_id'],
                'table_id' => $value['id'],
                'table_code' => $code,
                'round_id' => $number,
            ])->exists();
        }
        return $result;
    }


    public function generateNumber($code, $tableCode): void
    {
        $year = date('y');
        $month = date('n');
        $day = date('d');
        $firstNumber =self::getFirstNumberTable($code);
        for ($i = self::DEFAULT_NUMBER; $i <= self::ALL_NUMBER; $i++) {
            $number = $code . $year . self::MONTHS[$month] . str_pad($day, 2, '0', STR_PAD_LEFT) . str_pad($i, 4, '0', STR_PAD_LEFT);
            $insertData=[
                'class_id' => $tableCode['class_id'],
                'table_id' => $tableCode['id'],
                'table_code' => $code,
                'round_id' => $number,
                'original_win' => 0,
                'original_data' => '',
                'bonus_result' => '',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if($number===$firstNumber){
                $insertData['is_opening']=1;
                $insertData['is_first_round']=1;
                $insertData['opening_time']=strval(time()+2);
            }
            $this->model::updateOrInsert([
                'class_id' => $tableCode['class_id'],
                'table_id' => $tableCode['id'],
                'table_code' => $code,
                'round_id' => $number,
            ], $insertData);
        }
    }


    private static function getTodayFirstNumber(string $code): string
    {
        $year = date('y');
        $month = date('n');
        $day = date('d');
        return $code . $year . self::MONTHS[$month] . str_pad($day, 2, '0', STR_PAD_LEFT) . '0001';
    }


    public function generateSingleNumber($code, $tableInfo): void
    {
        $year = date('y');
        $month = date('n');
        $day = date('d');
        $firstNumber =self::getFirstNumberTable($code);
        for ($i = self::DEFAULT_NUMBER; $i <= self::ALL_NUMBER; $i++) {
            $number = $code . $year . self::MONTHS[$month] . str_pad($day, 2, '0', STR_PAD_LEFT) . str_pad($i, 4, '0', STR_PAD_LEFT);
            $insertData=[
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $code,
                'round_id' => $number,
                'original_win' => 0,
                'original_data' => '',
                'bonus_result' => '',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if($firstNumber===$number){
                $insertData['is_opening']=1;
                $insertData['is_first_round']=1;
                $insertData['opening_time']=strval(time()+2);
            }
            $this->model::updateOrInsert([
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $code,
                'round_id' => $number,
            ], $insertData);
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function  insertGameResult($data): void
    {
        try {
            if (isset($data[HandlerConf::CHANGE_SHOE_FIELD])) {
                event(new ChangeShoeEvent($data)); //换靴
            } elseif (isset($data[HandlerConf::TABLE_ERROR])) {
                event(new TableErrorEvent($data)); //桌台卡牌
            } elseif (isset($data[HandlerConf::BLACK_CARD_OUT])) {
                event(new BlackCardOutEvent($data)); //出黑卡
            } elseif (isset($data[HandlerConf::HAND_OPEN])) {
                $jackPot = $data[HandlerConf::BONUS_JACKPOT_FIELD];
                $ratio   = $data[HandlerConf::ARGUMENTS_RATIO_FIELD];
                unset($data[HandlerConf::BONUS_JACKPOT_FIELD], $data[HandlerConf::ARGUMENTS_RATIO_FIELD]);
                $tableInfo = TableCache::tableInfo($data['table_id']);
                $this->operationOpen($data, $tableInfo, $jackPot, $ratio);
            } else {
                $verifyData   =   self::verifyData($data);
                //todo 后续需要优化 后面可以改成事件
                $jackPot = $data[HandlerConf::BONUS_JACKPOT_FIELD];
                $ratio = $data[HandlerConf::ARGUMENTS_RATIO_FIELD];
                unset($data[HandlerConf::BONUS_JACKPOT_FIELD], $data[HandlerConf::ARGUMENTS_RATIO_FIELD]);
                $tableInfo = TableCache::tableInfo($data['table_id']);
                if($data['bureau_number']==self::getFirstNumberTable($data['table_id'])){
                    self::getNumberWait($data['table_id'],$data['bureau_number']);
                }
                $insertData =self::getUpdateData($tableInfo,$data,$jackPot,$verifyData);
                //这里需要保证换靴期数异常后修复
                BonusCache::storeChangeShoeBonus($insertData['table_code'], $insertData['round_id']);
                $this->model::updateOrInsert([
                    'class_id' => $tableInfo['class_id'],
                    'table_id' => $tableInfo['id'],
                    'table_code' => $data['table_id'],
                    'round_id' => $data['bureau_number'],
                ], $insertData);
                if($verifyData){
                    //并发应该不高
                   $this->notify($insertData, $jackPot, $data, $ratio, self::updateNextRoundOpen($data['bureau_number'],$data['table_id']), $tableInfo);
                }else{
                    self::closeTable($data['table_id']);
                    self::saveTableError($data);
                    console()->info('throw_pokerInfo ---' . json_encode([
                        'info'=>$data
                    ]));
                }
            }
        } catch (Throwable $exception) {
            console()->info('poker lottery consumer error ---' . json_encode([
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'data' => $data
            ]));
        }
    }


    /**
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     * @throws ContainerExceptionInterface
     */
    public function  QJHInsertGameResult($data): bool
    {
        try {
            console()->info('接收到千金汇转换的数据:' . Json::encode($data));
            $verifyData = self::verifyData($data);
            //todo 后续需要优化 后面可以改成事件
            $jackPot = $data[HandlerConf::BONUS_JACKPOT_FIELD];
            $ratio = $data[HandlerConf::ARGUMENTS_RATIO_FIELD];
            unset($data[HandlerConf::BONUS_JACKPOT_FIELD], $data[HandlerConf::ARGUMENTS_RATIO_FIELD]);
            $tableInfo = TableCache::tableInfo($data['table_id']);
            if ($data['bureau_number'] == self::getFirstNumberTable($data['table_id'])) {
                self::getNumberWait($data['table_id'], $data['bureau_number']);
                $this->judgeEveryDayOne($data);
            }
            $insertData = self::getUpdateData($tableInfo, $data, $jackPot, $verifyData);
            BonusCache::storeChangeShoeBonus($insertData['table_code'], $insertData['round_id']);
            $id=$this->model::where([
                'table_code' => $data['table_id'],
                'other_round_id'=>$data['third_original_data']['GameNo'],
                'round_id' => $data['bureau_number'],
            ])
            ->where('is_finish', '!=', 1)
            ->value('id');
            if(empty($id)){
                console()->info('当前开奖没有查到对应的局号'.Json::encode([
                        'table_code' => $data['table_id'],
                        'other_round_id'=>$data['third_original_data']['GameNo'],
                        'round_id' => $data['bureau_number']
                    ]));
                return  false;
            }
            $this->model::updateOrInsert([
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $data['table_id'],
                'other_round_id'=>$data['third_original_data']['GameNo'],
                'round_id' => $data['bureau_number'],
            ], $insertData);
            if ($verifyData) {
                //并发应该不高
                $this->notifyQJH($insertData, $jackPot, $data, $ratio, self::updateNextRoundOpen($data['bureau_number'], $data['table_id']), $tableInfo);
            }
            return true;
        }catch (Exception|Throwable $e){
            console()->info('当前的处理千金汇数据错误:'.Json::encode([
                 'message'=>$e->getMessage(),
                 'file'=>$e->getFile(),
                 'line'=>$e->getLine()
                ]));
            return false;
        }
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function judgeEveryDayOne($data): void
    {
        try {
            $roundId = $this->model::where([
                'table_code' => $data['table_id'],
                'round_id' => $data['bureau_number']
            ])->value('other_round_id');
            console()->info('当前千金汇每天第一局的id' . $roundId);
            if (!empty($roundId)) {
                return;
            }
            console()->info('第一局没有的话就开始修改局号为当前局' . Json::encode([
                    'round_id' => $data['bureau_number'],
                    'other_round_id' => $data['third_original_data']['GameNo'],
                ]));
            $result = $this->model::where([
                'table_code' => $data['table_id'],
                'round_id' => $data['bureau_number']
            ])->update([
                'other_round_id' => $data['third_original_data']['GameNo']
            ]);
            console()->info('第一局没有修改前局结果' . Json::encode([
                    'round_id' => $data['bureau_number'],
                    'other_round_id' => $data['third_original_data']['GameNo'],
                    'result' => $result
                ]));
        }catch (Exception |Throwable $e){
            console()->info('当前第一局'.Json::encode([
                    'msg'=>$e->getMessage(),
                    'file'=>$e->getFile(),
                    'line'=>$e->getLine(),
                ]));
        }
    }


    /**
     * @param $data
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function  QJHLostInsertGameResult($data)
    {
        try {
            console()->info('接收到千金汇转换的数据:' . Json::encode($data));
            $verifyData = self::verifyData($data);
            //todo 后续需要优化 后面可以改成事件
            $jackPot = $data[HandlerConf::BONUS_JACKPOT_FIELD];
            $ratio = $data[HandlerConf::ARGUMENTS_RATIO_FIELD];
            unset($data[HandlerConf::BONUS_JACKPOT_FIELD], $data[HandlerConf::ARGUMENTS_RATIO_FIELD]);
            $tableInfo = TableCache::tableInfo($data['table_id']);
            if ($data['bureau_number'] == self::getFirstNumberTable($data['table_id'])) {
                self::getNumberWait($data['table_id'], $data['bureau_number']);
            }
            $insertData = self::getUpdateData($tableInfo, $data, $jackPot, $verifyData);
            BonusCache::storeChangeShoeBonus($insertData['table_code'], $insertData['round_id']);
            $id=$this->model::where([
                'table_code' => $data['table_id'],
                'other_round_id'=>$data['third_original_data']['GameNo'],
                'round_id' => $data['bureau_number']
            ])->value('id');
            if(empty($id)){
                console()->info('当前开奖没有查到对应的局号'.Json::encode([
                        'table_code' => $data['table_id'],
                        'other_round_id'=>$data['third_original_data']['GameNo'],
                        'round_id' => $data['bureau_number']
                    ]));
                return  false;
            }
            $this->model::updateOrInsert([
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $data['table_id'],
                'other_round_id'=>$data['third_original_data']['GameNo'],
                'round_id' => $data['bureau_number'],
            ], $insertData);
            if ($verifyData) {
                //并发应该不高
                console()->info('lost开始补单');
                $this->notifyQJHLost($insertData, $jackPot, $data, $ratio, $tableInfo);
            }
            return true;
        }catch (Exception|Throwable $e){
            console()->info('当前的处理千金汇数据错误:'.Json::encode([
                    'message'=>$e->getMessage(),
                    'file'=>$e->getFile(),
                    'line'=>$e->getLine()
                ]));
            return false;
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function operationOpen($data, $tableInfo, $jackPot, $ratio): void
    {
        try {
            if ($data[HandlerConf::HAND_OPEN] == HandlerConf::HAND_OPEN_REMOTE) {
                $this->shoeReparation($data, $tableInfo, $jackPot, $ratio);
            }
            if ($data[HandlerConf::HAND_OPEN] == HandlerConf::HAND_OPEN_LOCAL) {
                $this->throwOpen($data, $jackPot, $ratio);
            }
        }catch (Throwable|Exception $e){
            console()->info('operationOpen ---' . json_encode([
                'message'=>$e->getMessage(),
                'file'=>$e->getFile(),
                'trace'=>$e->getTraceAsString(),
            ]));
        }
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function throwOpen($data, $jackPot, $ratio): void
    {
        if(!$this->isThrowGameOpen($data['bureau_number'])){
            return;
        }
        $this->handOpenGame($data, $jackPot, $ratio);
        NotifyProxy::notifyOpenGameResult([
            'round_id' => $data['bureau_number'],
            'type'=>1,
            'is_handle_open'=>1,
        ]);
    }



    public function isThrowGameOpen($roundId): bool
    {
       return  GameResult::where('round_id',$roundId)
            ->where('original_data','<>','')
            ->where('is_bonus',3)
            ->exists();
    }

    /**
     * 牌靴补拍
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function shoeReparation($data, $tableInfo, $jackPot, $ratio): void
    {
        if(!self::judgementAskIsOpen($data['bureau_number'])){
            echo '已开奖不需要补单:'.$data['bureau_number'],PHP_EOL,PHP_EOL;
            return ;
        }
        console()->info('开奖补开奖结果且开奖:shoeReparation ---' .json_encode([
            'round_id'=>$data['bureau_number'],
            'data'=>$data
        ]));
        //todo 后续需要优化 后面可以改成事件   这里的期号必须是对的 然后结果必须的是对的
        $insertData = [
            'class_id' => $tableInfo['class_id'],
            'table_id' => $tableInfo['id'],
            'table_code' => $data['table_id'],
            'round_id' => $data['bureau_number'],
            'original_data' => Json::encode($data),
            'bonus_result' => Json::encode($jackPot),
            'original_win' => $data['winner_mark'],
            'updated_at' => date('Y-m-d H:i:s'),
            'player_pair' => $data['player_pair'],
            'banker_pair' => $data['banker_pair'],
            'which_win' => $data['which_win'],
            'is_finish' => 1,
            'is_opening'=>1,
            'start_time'=>strval(time()),
            'end_time'=>strval(time()),
            'opening_time'=>strval(time()),
        ];

        $this->model::updateOrInsert([
            'class_id' => $tableInfo['class_id'],
            'table_id' => $tableInfo['id'],
            'table_code' => $data['table_id'],
            'round_id' => $data['bureau_number'],
        ], $insertData);
        $pushResult = NotifyProxy::notifyOpenGameResult([
            'round_id' => $data['bureau_number'],
            'table_code'=>$data['table_id'],
            'type'=>6,
        ]);
        console()->info('远端补开奖结果推送 --- '.json_encode([
            'push_result'=>$pushResult,
            'round_id' => $data['bureau_number'],
            'table_code'=>$data['table_id'],
        ]));
        $this->handOpenGame($data,$jackPot,$ratio);

    }

    public function judgementAskIsOpen(string $roundId): bool
    {
        //bureau_number
        return  GameResult::where('round_id',$roundId)
            ->where('is_finish',-1)
            ->where('original_data','')
            ->where('is_bonus',1)
            ->exists();
    }

    public static function saveTableError($data): void
    {
        TableErr::insert([
            'table_code'=>$data['table_id'],
            'round_id'=>$data['bureau_number'],
            'original_data'=>Json::encode($data),
            'create_time'=>time(),
        ]);
    }

    /**
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     * @throws ContainerExceptionInterface
     */
    private  static function closeTable(string $tableCode): void
    {
        $result=Table::where(['code'=>$tableCode])->update(['status'=>2]);
        TableCache::delTableInfo($tableCode);
        console()->info('closeTable ---' . json_encode([
            'tableCode' => $tableCode,
            'close_result'=>$result
        ]));
    }

    public static function getUpdateData($tableInfo,$data,$jackPot,$verify): array{
        if($verify) {
              $insertData=[
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $data['table_id'],
                'round_id' => $data['bureau_number'],
                'original_data' => Json::encode($data),
                'bonus_result' => Json::encode($jackPot),
                'original_win' => $data['winner_mark'],
                'updated_at' => date('Y-m-d H:i:s'),
                'player_pair' => $data['player_pair'],
                'banker_pair' => $data['banker_pair'],
                'which_win' => $data['which_win'],
                'is_finish' => 1,
                'end_time'=>strval(time()),
            ];
            if($data['bureau_number']===self::getFirstNumberTable($data['table_id'])){
                $insertData['is_first_round']=1; //标识一下当天的第一局 //没有会直接插入
                $insertData['is_opening']=1;
            }
            return $insertData;
        }else{
            return  [
                'class_id' => $tableInfo['class_id'],
                'table_id' => $tableInfo['id'],
                'table_code' => $data['table_id'],
                'round_id' => $data['bureau_number'],
                'original_data' => '',
                'bonus_result' => '',
                'original_win' => 0,
                'create_at'=>date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
                'player_pair' => 0,
                'banker_pair' => 0,
                'which_win' => 0,
                'is_finish' => 1,
                'is_stuck'=>2,
            ];
        }
    }


    public static function verifyData(array $data): bool
    {
        $pokerInfo   =   $data['poker_info'];
        if(count($pokerInfo['player'])<HandlerConf::POKER_INFO_LEES_POKER
            ||
            count($pokerInfo['banker'])<HandlerConf::POKER_INFO_LEES_POKER
        ){
            return false;
        }
        return true;
    }


    public static function updateNextRoundOpen(string $bureauNumber,string $tableCode): array
    {

        $beforeId = GameResult::where('round_id', $bureauNumber)
            ->where('table_code',$tableCode)
            ->value('id');
        $next = GameResult::where('id', '>', $beforeId)
            ->where('table_code',$tableCode)
            ->where('is_finish', -1)
            ->first(['round_id', 'id']);
        $idData = $next->toArray();
        $time  = time();
        GameResult::where([
            'round_id' => $idData['round_id'],
            'id' => $idData['id'],
        ])->update([
            'is_opening' => 1,
            'opening_time' => strval($time),
            'start_time'=>strval($time)
        ]);
        return $idData;
    }


    public static function updateNextRoundOpenAccept(string $bureauNumber,string $tableCode): array
    {

        $beforeId = GameResult::where('round_id', $bureauNumber)
            ->where('table_code',$tableCode)
            ->value('id');
        $next = GameResult::where('id', '>', $beforeId)
            ->where('table_code',$tableCode)
            ->where('is_finish', -1)
            ->first(['round_id', 'id']);
        $idData = $next->toArray();
        $time  = time();
        GameResult::where([
            'round_id' => $idData['round_id'],
            'id' => $idData['id'],
        ])->update([
            'is_opening' => 1,
            'opening_time' => strval($time + 2),
            'start_time'=>strval($time)
        ]);
        return $idData;
    }

    /**
     * @param $tableCode
     * @param $bureauNumber
     * @return int 可以等待6秒
     */
    public static function  getNumberWait($tableCode,$bureauNumber): int
    {
        $count=0;
        //临界点这边期号好没有生成 会报错
        do{
            $beforeId = GameResult::where('round_id', $bureauNumber)
                ->where('table_code',$tableCode)
                ->value('id');
            $beforeId=intval($beforeId);
            if(!empty($beforeId)){
                $count = GameResult::where('id', '>=', $beforeId)->count();
            }
            if(!empty($beforeId) && $count>1){
                break;
            }
            //等待2秒检查一次
            Coroutine::sleep(2);
        }while($beforeId<=0 || $count<2);
        return $beforeId;
    }

    const DEFAULT_BONUS = 'none';


    public function notify($insertData, $jackPot, $data, $ratio, $nextData, $tableInfo): void
    {
        //控制协程数量，也可以不控制应为并发量不高 这里不做异步开奖同步开完在读取一个MQ消息
        //会出现并发看奖的情况吗,逻辑上面是不会出现的
        go(function () use ($insertData, $jackPot, $data, $ratio, $nextData, $tableInfo) { //异步处理
            try {
                //卡牌是否自动开奖，如设置手动开奖那么需要后台手动开 会不会有oom 开完奖在通知
                if (!self::getIsStuckStatus($insertData['round_id'], $insertData['table_code'], $tableInfo)) {
                       //异常不开奖
                        $this->openGameResult(
                        $insertData['round_id'],
                        $insertData['table_code'],
                        $ratio,
                        $insertData,
                        $insertData['original_data'],
                        $jackPot,
                    );
                } else {
                    //更改当前的状态
                    self::updateGetResultData($insertData['round_id'], $insertData['table_code']);
                    console()->info('卡牌不自动开 ---' . json_encode([
                        'round_id' => $insertData['round_id'],
                        'table_code' => $insertData['table_code'],
                    ]));
                }
                $historyData = $this->getHistory($insertData['table_code'], $insertData['round_id']);
                $totalData = $this->getTotalData($insertData['table_code']);
                [$banker, $player] = self::getGetPokerInfo($data);
                container()->get(WebWsService::class)->sendBaccarat('open_result', [
                    'table_id' => $insertData['table_code'],
                    'new_number' => container()->get(GameResultService::class)->getNextNumber($insertData['table_code']),
                    'history' => $historyData,
                    'total' => $totalData,
                    'bureau_number' => $insertData['round_id'],
                    'banker' => $banker,
                    'player' => $player,
                ]);
                $tableInfo = TableCache::tableInfo($insertData['table_code'], ['betting_time','push_url','public_red_limit_rules','red_limit_rules']);
                $nextData['time'] = $tableInfo['betting_time'];
                $nextData['type'] = 'notify';
                $nextData['table_code'] = $insertData['table_code'];
                $pushResult = NotifyProxy::notifyOpenGameResult([
                    'round_id' => $insertData['round_id'],
                    'type'=>1,
                ]);
                !isset($data['stop_timer']) && self::notifyTimer($insertData, $nextData, $tableInfo);
                console()->info('openGameResultNotify --- ' . json_encode([
                    'notifyResult' => $pushResult,
                    'data' => $data,
                ]));
            }catch (Throwable $exception){
                console()->info('notify-go-coroutine ---' . json_encode([
                    'error' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'data' => $data
                ]));
            }
        });
    }


    /**
     * @param $insertData
     * @param $jackPot
     * @param $data
     * @param $ratio
     * @param $nextData
     * @param $tableInfo
     * @return void
     */
    public function notifyQJH($insertData, $jackPot, $data, $ratio, $nextData, $tableInfo): void
    {
        //控制协程数量，也可以不控制应为并发量不高 这里不做异步开奖同步开完在读取一个MQ消息
        //会出现并发开奖的情况吗,逻辑上面是不会出现的
        go(function () use ($insertData, $jackPot, $data, $ratio, $nextData, $tableInfo) { //异步处理
            try {
               //千金汇没有卡牌的过程
                $this->openQJHGameResult(
                    $insertData['round_id'],
                    $insertData['table_code'],
                    $ratio,
                    $insertData,
                    count($data['poker_info']['banker']),
                    self::getTigerRatioField($data),
                    $data[HandlerConf::BONUS_BANKER_SIX_MARK_FIELD],
                    $insertData['original_data'],
                    $jackPot,
                );
                //获取当前桌台的前三期开奖结果
                $historyData = $this->getHistory($insertData['table_code'], $insertData['round_id']);

                $totalData = $this->getTotalData($insertData['table_code']);
                [$banker, $player] = self::getGetPokerInfo($data);
                container()->get(WebWsService::class)->sendBaccarat('open_result', [
                    'table_id' => $insertData['table_code'],
                    'new_number' => container()->get(GameResultService::class)->getNextNumber($insertData['table_code']),
                    'history' => $historyData,
                    'total' => $totalData,
                    'third'=>true,
                    'bureau_number' => $insertData['round_id'],
                    'banker' => $banker,
                    'player' => $player,
                ]);
                $pushResult = NotifyProxy::notifyOpenGameResult([
                    'round_id' => $insertData['round_id'],
                    'category'=>'qjh',
                    'type'=>1,
                ]);
                console()->info('QJHOpenGameResultNotify --- ' . json_encode([
                        'notifyResult' => $pushResult,
                        'data' => $data,
                    ]));
            }catch (Throwable $exception){
                console()->info('QJHNotify-go-coroutine ---' . json_encode([
                        'error' => $exception->getMessage(),
                        'file' => $exception->getFile(),
                        'line' => $exception->getLine(),
                        'data' => $data
                    ]));
            }
        });
    }


    private function getTigerRatioField($data):array{
        return array_filter([
            HandlerConf::TIGER_PAIR_RATIO_FIELD=> $data[HandlerConf::TIGER_PAIR_RATIO_FIELD]??HandlerConf::BONUS_NONE_FIELD,
            HandlerConf::TIGER_POKER_RATIO_FILED=> $data[HandlerConf::TIGER_POKER_RATIO_FILED]??HandlerConf::BONUS_NONE_FIELD,
        ]);
    }


    /**
     * @param $insertData
     * @param $jackPot
     * @param $data
     * @param $ratio
     * @param $nextData
     * @param $tableInfo
     * @return void
     */
    public function notifyQJHLost($insertData, $jackPot, $data, $ratio, $tableInfo): void
    {
        //控制协程数量，也可以不控制应为并发量不高 这里不做异步开奖同步开完在读取一个MQ消息
        //会出现并发看奖的情况吗,逻辑上面是不会出现的
        go(function () use ($insertData, $jackPot, $data, $ratio, $tableInfo) { //异步处理
            try {
                console()->info('当前的lost开间开始');
                //千金汇没有卡牌的过程
                $this->openQJHGameResult(
                    $insertData['round_id'],
                    $insertData['table_code'],
                    $ratio,
                    $insertData,
                    count($data['poker_info']['banker']),
                    self::getTigerRatioField($data),
                    $data[HandlerConf::BONUS_BANKER_SIX_MARK_FIELD],
                    $insertData['original_data'],
                    $jackPot,
                );
            }catch (Throwable $exception){
                console()->info('QJHNotify-go-coroutine ---' . json_encode([
                        'error' => $exception->getMessage(),
                        'file' => $exception->getFile(),
                        'line' => $exception->getLine(),
                        'data' => $data
                    ]));
            }
        });
    }

    /**
     * @param string $roundId
     * @param string $tableCode
     * @param int $status
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private static function updateGetResultData(string $roundId, string $tableCode, int $status = 3): void
    {
        console()->info('updateGetResultData --- '. json_encode([
            'round_id' => $roundId,
            'table_code' => $tableCode,
            'status' => $status,
        ]));
        GameResult::where([
            'table_code' => $tableCode,
            'round_id' => $roundId,
        ])->update([
            'is_bonus' => $status,
        ]);

    }

    /**
     * @param array $data
     * @return string[]
     */
    public static function getGetPokerInfo(array $data): array
    {
        $pokerInfo = $data['poker_info'];
        $playerPokerInfo = $bankerPokerInfo = HandlerConf::DEFAULT_POKER_INFO;
        foreach ($pokerInfo as $key => $value) {
            foreach ($value as $v) {
                if ($key == 'player') {
                    $playerPokerInfo .= HandlerConf::OTHER_FLOWER_MARK[$v['flower']] . '-' . $v['rank'] . '-' . $v['pointer'] . '|';
                } else {
                    $bankerPokerInfo .= HandlerConf::OTHER_FLOWER_MARK[$v['flower']] . '-' . $v['rank'] . '-' . $v['pointer'] . '|';
                }
            }
        }
        return [$bankerPokerInfo, $playerPokerInfo];
    }


    public static function getIsStuckStatus($roundId, $tableCode, $tableInfo): bool
    {
        //直接单独设置桌台的关闭开奖是无效的
        $isAutoOpen = $tableInfo['auto_open'] == HandlerConf::TABLE_AUTO_CLOSE;
        $isStuck = intval(GameResult::where([
                'round_id' => $roundId,
                'table_code' => $tableCode,
            ])->value('is_stuck')) == HandlerConf::TABLE_STUCK_YES;
        //首先判断是不是卡牌了,如果此局卡牌，在判断这句是不是自动开如果是自动开就自动开,没卡牌直接自动开,如果设置了卡牌不自动开就不开
        return $isStuck && $isAutoOpen;
    }


    public static function notifyTimer($insertData, $nextData, $tableInfo): void
    {
        go(function () use ($insertData, $nextData, $tableInfo) {
            $timer = null;
            $initTime    = $tableInfo['betting_time'];
            $robotSecond = self::robotSecond($insertData['table_code']);
            RobotCache::delBetSecond($insertData['table_code']);
            $timer = Timer::tick(1000, function () use (&$timer, &$initTime, $insertData, $nextData,$tableInfo,$robotSecond) {
                if(ChangeShoeCache::existBlackCardOutNotAllowedBet($insertData['table_code'])){
                    $timer && Timer::clear($timer);
                    self::sendStopTimer($nextData,$insertData);
                    GoodNoticeCache::deleteGoodNotice($insertData['table_code']); //删除当前期的好路提示
                    return ;
                }
                $nextData['time'] = $initTime;
                $nextData['type'] = 'notify';
                $nextData['table_code'] = $insertData['table_code'];
                $nextData['normal_bet'] = true;
                $nextData['now_round']= $insertData['round_id'];
                NotifyProxy::notifyIpad($insertData['table_code'], $nextData);
                if($initTime==HandlerConf::NOTIFY_BET_LESS){
                    self::notifyBetLessSecond($insertData['round_id'],$insertData['table_code']);
                }//提前通知
                $userCollection = array_filter(array_keys(WebWsCache::getTableUser($insertData['table_code'])));
                unset($nextData['id'], $nextData['type']);
                !empty($userCollection) && container()->get(WebWsService::class)->sendTableMsg(
                    $insertData['table_code'],
                    'open_timer'
                    , $nextData);
                GoodNoticeCache::changeGoodNotice($insertData['table_code'],$initTime);
                //注释掉机器人投注
                //self::robotBet($insertData['table_code'],$initTime,$robotSecond,$nextData['round_id'],$tableInfo);
                $initTime--;
                if ($initTime < 0) {
                    $timer && Timer::clear($timer);
                    GoodNoticeCache::deleteGoodNotice($insertData['table_code']); //删除当前期的好路提示
                    //RobotCache::delRobotCounterBet($insertData['table_code']);
                }
            });
        });
    }

    /**
     * @param $table
     * @param $timer
     * @param $robotSecond
     * @param $roundId
     * @param $tableInfo
     * @return void
     */

    public static function robotBet($table,$timer,$robotSecond,$roundId,$tableInfo): void
    {
        go(function () use($table,$timer,$robotSecond,$roundId,$tableInfo){
            try {
                if(!isset($robotSecond[$timer])) return ;
                //当前这里秒那些人投注
                $moneyBet   =RobotCache::getRobotMoney($table);
                if(empty($moneyBet)) return ;
                //参与投注的必须是有钱人
                foreach ($moneyBet as  $userId=>$money){
                    $gamePlay=RobotCache::getRobotGameplay();
                    [$initBetMoney,$maxBetMoney]=MemoryCache::getLimitMinForRobot($gamePlay,$tableInfo);
                    if(
                        $initBetMoney<=RobotCache::getMoneyZero() ||
                        $maxBetMoney<=RobotCache::getMoneyZero()
                    ){
                        continue;
                    }
                    //保证每一局都有人投注
                    if($money<$initBetMoney){ //不能投注需要一直有钱投注
                        $robotService=container()->get(RobotService::class);
                        $addRobotMoney=$robotService::getMoney($robotService::getRobotMoney($initBetMoney,$maxBetMoney));
                        RobotCache::addMoney($table,$userId,$addRobotMoney);
                        //加钱还是要加的
                        $moneyBet[$userId]=[
                            'game_pay'=>$gamePlay,
                            'money'=>$money +$addRobotMoney,
                            'init_bet'=>$initBetMoney,
                            'max_bet'=>$maxBetMoney,
                        ];
                    }else{
                        $moneyBet[$userId]=[
                            'game_pay'=> $gamePlay,
                            'money'=>$money,
                            'init_bet'=>$initBetMoney,
                            'max_bet'=>$maxBetMoney
                        ];
                    }

                }
                self::realBet($moneyBet,$table,$roundId);
            } catch (Throwable|Exception $e) {
                console()->info('robotBet ---' . json_encode([
                    'msg'=>$e->getMessage(),
                    'line'=>$e->getLine(),
                    'file'=>$e->getFile(),
                    'trace'=>$e->getTrace(),
                ]));
            }
        });
    }


    /**
     * @param $moneyBet
     * @param $tableCode
     * @param $roundId
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public static function realBet($moneyBet,$tableCode,$roundId): void
    {
        $moneyBet             =  array_values(self::getRobotUserMoney($moneyBet));
        //每次投注只取的人数来随机
        $betCount             =  mt_rand(1,intval(ceil(count($moneyBet)/2)));//随机投注次数
        $nickCollection       =  RobotCache::getRobotNickNameMix($tableCode);
        for ($i=0;$i<$betCount;$i++){
            $index   =  mt_rand(0,count($moneyBet)-1); //随机那些人投注
            $userMoney= $moneyBet[$index];
            if(!isset($nickCollection[$userMoney['unique']])){
                continue;
            }
            //需要分玩儿法
            $gamPlay     =$userMoney['game_play'];
            $betMoney=RobotCache::getBetMoney(
                $userMoney['money'],
                $userMoney['init_bet'],
                $userMoney['max_bet'],
                $gamPlay,
                $userMoney['unique'],
                $tableCode,
            );
            //echo '投注金额:'.$betMoney,'当前的玩儿法:'.$gamPlay,PHP_EOL,PHP_EOL;
            if($betMoney<=0)continue;
            //这里改成队列存储  里面判断下注的时候
            RobotBet::insert([
                'table_code'=>$tableCode,
                'round_id'=>$roundId,
                'seat'=>1,
                'game_play'=>$gamPlay,
                'user_nick'=>$nickCollection[$userMoney['unique']],
                'bet'=>$betMoney,
            ]);
            //减去机器人的余额 增加一个hash 去判断当前的机器人的投注金额
            RobotCache::incrRobotCounterBet($tableCode,$userMoney['unique'],$gamPlay,$betMoney);
            RobotCache::deductMoney($tableCode,$userMoney['unique'],floatval($betMoney));
        }
        NotifyProxy::notifyBet($tableCode,$roundId,[]);
    }

    private  static function getRobotUserMoney($moneyBet): array
    {
        $newData=[];
        foreach ($moneyBet as $key=>$value){
            $newData[$key]=[
                'money'=>$value['money'],
                'unique'=>$key,
                'game_play'=>$value['game_pay'],
                'init_bet'=>$value['init_bet'],
                'max_bet'=>$value['max_bet'],
            ];
        }
        return $newData;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public static function robotSecond($table):array{
       return  RobotCache::betSecond($table);
    }


    /**
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     * @throws ContainerExceptionInterface
     */
    public static function sendStopTimer($nextData,$insertData): void
    {
        $nextData['time'] = 0;
        $nextData['type'] = 'notify';
        $nextData['table_code'] = $insertData['table_code'];
        $nextData['normal_bet'] = true;
        $nextData['now_round']= $insertData['round_id'];
        NotifyProxy::notifyIpad($insertData['table_code'], $nextData);
        $userCollection = array_filter(array_keys(WebWsCache::getTableUser($insertData['table_code'])));
        unset($nextData['id'], $nextData['type']);
        !empty($userCollection) && container()->get(WebWsService::class)->sendTableMsg(
            $insertData['table_code'],
            'open_timer'
            , $nextData);
    }




    public static function notifyBetLessSecond(string  $roundId,string $tableCode): void
    {
        go(function ()use($roundId,$tableCode){
            try {
                $pushResult = NotifyProxy::notifyOpenGameResult([
                    'round_id' => $roundId,
                    'table_code'=>$tableCode,
                    'type'=>2,
                ]);
                console()->info('notifyBetLessSecond --- ' . json_encode([
                    'round_id' => $roundId,
                    'table_code' => $tableCode,
                    'pushResult' => $pushResult,
                ]));
            }catch (Throwable $exception){
                console()->info('notifyBetLessSecond ---' . json_encode([
                    'error' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace'=>$exception->getTraceAsString(),
                ]));
            }
        });
    }

    private static function getSeiUri($tableCode): string
    {
        return sprintf(env('VIDEO_NOTIFY_BASE_URL'), strtolower($tableCode));
    }

    /**
     * @param string $path
     * @param array $options
     * @return ResponseInterface
     * @throws GuzzleException
     */
    public static function sendInsidePost(string $path, array $options): ResponseInterface
    {
        return self::getInsideClient()->post($path, $options);
    }


    private static function getInsideClient(): Client
    {
        return new Client([
            RequestOptions::VERIFY => false,
        ]);
    }

    /**
     * @param $tableCode
     * @param $roundId
     * @return array
     */
    public function getHistory($tableCode, $roundId): array
    {
        [$changeShoe, $id] = self::getChangeShoeId($tableCode);
        $openID = GameResult::where([
            'table_code' => $tableCode,
            'round_id' => $roundId,
        ])->value('id');
        //取当前换靴后到当前这条的前两条已经开过的结果
        $beforeData = GameResult::where([
            'table_code' => $tableCode,
            'is_finish' => 1,
        ])->where('id', $this->getChangeShoeCompare($changeShoe), $id)
            ->where('id', '<=', $openID)
            ->where('original_data','<>','')
            ->orderBy('id', 'desc')
            ->select(['table_code', 'round_id', 'which_win', 'player_pair', 'banker_pair', 'original_data'])
            ->limit(3)
            ->get();
        return $beforeData->isEmpty() ? [] : $beforeData->toArray();
    }

    public function getChangeShoeCompare($changeShoe): string
    {
        return $changeShoe ? '>' : '>=';
    }

    /**
     * @param $tableCode
     * @param int $limit
     * @return array
     */
    public function getLastAlreadyThreeOpenBonus($tableCode, int $limit = 3): array
    {
        [$changeShoe,$id] = self::getChangeShoeId($tableCode);
        $beforeData = GameResult::where([
            'table_code' => $tableCode,
            'is_finish' => 1,
        ])->where('original_data','<>','')
            ->where('id', self::changeShoeJudge($changeShoe), $id)
            ->select(['id','table_code', 'round_id', 'which_win', 'player_pair', 'banker_pair', 'original_data'])
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();
        $data=$beforeData->toArray();
        if(empty($data)) return [];
        $sort=array_column($data,'id');
        array_multisort($sort, SORT_ASC, $data);
        foreach ($data as $key=>$value){
            $original=Json::decode($value['original_data']);
            //1 没有 2 闲  3 庄  4  庄闲都是对子
            if($original['player_pair']==1 && $original['banker_pair']==1){
                $original['winner_pair_mark']=4;
            }elseif($original['player_pair']==0 && $original['banker_pair']==0){
                $original['winner_pair_mark']=1;
            }elseif ($original['player_pair']==1 && $original['banker_pair']==0){
                $original['winner_pair_mark']=2;
            }elseif ($original['player_pair']==0 && $original['banker_pair']==1){
                $original['winner_pair_mark']=3;
            }
            $data[$key]['original_data']=Json::encode($original);
        }
        return $data;
    }


    public static function getChangeShoeId(string $tableCode):array{
        $isChangeShoeCount=GameResult::where([
            'table_code' => $tableCode,
            'is_finish' => 1,
            'is_change_shoe' => 1,
        ])->count();
        //如果没有换靴记录
        if($isChangeShoeCount==0){
            $id=GameResult::where([
                'table_code' => $tableCode,
                'is_finish' => 1,
            ])->where('original_data','<>','')
                ->orderBy('id','asc')
                ->limit(1)
                ->value('id');
            return [false,intval($id)];
        }else{
            $id=GameResult::where([
                'table_code' => $tableCode,
                'is_finish' => 1,
                'is_change_shoe' => 1,
            ])->orderBy('id','desc')
                ->limit(1)
                ->value('id');
            return [true,intval($id)];
        }
    }


    public static function changeShoeJudge(bool $judge):string{
        return $judge ? '>' : '>=';
    }

    public  function openGameResultAndFirstRound($baccaratNumber, $tableCode):array{
        /**
         *1.牌靴不管到了第二天就直接开第二天期号
         *2.大厅端到了凌晨会直接直接生成第一期然后标识当天的第一期
         *3.大厅端接受到开奖结果会直接插入，然后在开奖 那说明我开奖的时候已经有了第一期的结果 并且标识了当前的第一期
         *4.那说明我下面一定会查到当两期的结果
         */
        $getNumberCollection['today']=$baccaratNumber;
        //当前的第一期，一定是要用传过来的期号
        $todayFirstId=GameResult::where([
            'round_id'=>$baccaratNumber,
            'table_code'=>$tableCode,
        ])->value('id');
        //上一天第一期的id
        $lastDayFirstId=GameResult::where([
            'table_code'=>$tableCode,
            'is_first_round'=>1,
        ])->where('id','<',$todayFirstId)
            ->orderBy('id','desc')
            ->limit(1)
            ->value('id');
        if(empty($lastDayFirstId)) $lastDayFirstId=0;
        //昨天的最后一期
        $lastBaccaratNumber=GameResult::where('table_code',$tableCode)
            ->where('id','>=',$lastDayFirstId)
            ->where('id','<',$todayFirstId)
            ->where('is_opening',1)
            ->where('is_finish',-1)
            ->where('original_data','')
            ->orderBy('id','desc') //倒叙排只开最后一期,应为如果中间的有开那么就是异常数据
            ->limit(1)
            ->value('round_id');
        if(!empty($lastBaccaratNumber)) {
            $getNumberCollection['lastDay'] = $lastBaccaratNumber;
        }
        return $getNumberCollection;
    }

    /**
     * @param $baccaratNumber
     * @param $tableCode
     * @param $ratio
     * @param $insertData
     * @param string $originalData
     * @param array $bonusResult
     * @return string
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function openGameResult($baccaratNumber, $tableCode, $ratio,$insertData,string $originalData = '', array $bonusResult = []): string
    {
        try {
            $tableInfo = TableCache::tableInfo($tableCode, ['id', 'class_id']);
            $tableId = $tableInfo['id'];
            //判断是开的是否是今天的第一期
            if($baccaratNumber!==self::getFirstNumberTable($tableCode)) {
                $betData = UserBet::where([
                    'round_id' => $baccaratNumber,
                    'table_id' => $tableId,
                    'bet_status' => HandlerConf::BET_NO,
                ])->select(['id', 'bet_code', 'round_id','game_play', 'bet', 'user_id', 'sn'])
                    ->get();
                //没有投注的用户 直接更改状态
                if ($betData->isEmpty()) {
                    self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
                    return 'SUCCESS';
                }
                $betData=$betData->toArray();
            }else{
                $numbers=$this->openGameResultAndFirstRound($baccaratNumber,$tableCode);
                $betData=UserBet::whereIn('round_id',array_values($numbers))->where([
                        'table_id' => $tableId,
                        'bet_status' => HandlerConf::BET_NO,
                    ])
                    ->select(['id', 'bet_code','round_id', 'game_play', 'bet', 'user_id', 'sn'])
                    ->get();
                //为空当前期肯定是需要开的把当前期标识为已经开奖 为空说明前一天的最后一期也是空的
                if ($betData->isEmpty()){
                    self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
                    return 'SUCCESS';
                }
                $betData=$betData->toArray();
                $this->updateSecondNumber($betData,$numbers,$insertData,$tableCode,$tableId);
            }
            $betData = array_chunk($betData, self::OPEN_LOTTERY);
            $rateCollection = $ratio;
            $tie            = $bonusResult[HandlerConf::BONUS_SAME_POINTER_FIELD];
            $parallel       = new Parallel(count($betData));
            redis()->set('wait:settlement:end',1,5);
            foreach ($betData as $key => $bets) {
                $parallel->add(function () use ($bets, $rateCollection, $bonusResult, $originalData,$tableCode,$tie) {
                    foreach ($bets as $bet) {
                        try {
                            //取出玩法对应的赔率
                            $relationMapping = HandlerConf::DEFAULT_BONUS_BETS[$bet['game_play']];
                            $bonusPlay = [];
                            //去除当前玩法未中奖的玩儿法
                            foreach ($relationMapping as $value) {
                                if (
                                    !isset($bonusResult[$value])
                                    ||
                                    $bonusResult[$value]==self::DEFAULT_BONUS
                                ) continue;
                                $bonusPlay[$bonusResult[$value]]  = $bonusResult[$value];
                            }
                            if (empty($bonusPlay)) { //当前对应的赔率都没中奖 即使买了这个玩法也是没中奖
                                //和局没有中奖退款庄闲
                                if($tie==HandlerConf::BONUS_SAME_POINTER_FIELD && in_array($bet['game_play'], HandlerConf::ONLY_TIE_REFUND)){
                                    event(new LotteryRefundBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }else{
                                    event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => self::DEFAULT_BONUS,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                }
                            } else {
                                //当前的玩法 庄的玩法有几种不能同时存在
                                $ratioData = 0;
                                $betCode = self::DEFAULT_BONUS; //上面已经去除未中奖的玩儿法
                                foreach ($bonusPlay as $bonusRatio) {
                                    $ratioData = $rateCollection[$bonusRatio];
                                    $betCode = $bonusRatio;
                                }
                                //如果ratio等于0 说明当前的赔率桌台没有开
                                if ($ratioData == 0) {
                                    event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => $betCode,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                } else {
                                    event(new LotteryBonusEvent([
                                        'ratio' => $ratioData,
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_code' => $betCode,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }
                            }
                        } catch (Throwable $exception) {
                            console()->info('openGameResult-bonus ---' . json_encode([
                                'error' => $exception->getMessage(),
                                'file' => $exception->getFile(),
                                'line' => $exception->getLine(),
                                'data' => $bet,
                                'trace'=>$exception->getTraceAsString(),
                            ]));
                        }
                    }
                }, $key . '_bets');
            }
            //开奖等待开完
            $parallel->wait();
            self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
            return 'SUCCESS';
        } catch (Throwable $exception) {
            console()->info('openGameResult-Error ---' . json_encode([
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace'=>$exception->getTraceAsString(),
            ]));
            return 'FAIL';
        }
    }


    /**
     * 千金汇开奖
     * @param $baccaratNumber
     * @param $tableCode
     * @param $ratio
     * @param $insertData
     * @param $tigerRatio
     * @param $bankerNumber
     * @param bool $isSix
     * @param string $originalData
     * @param array $bonusResult
     * @return string
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function openQJHGameResult($baccaratNumber, $tableCode, $ratio,$insertData,$bankerNumber,$tigerRatioField,bool $isSix=false,string $originalData = '', array $bonusResult = []):string
    {
        try {
            console()->info('当前的开奖局号:'.$baccaratNumber);
            $tableInfo = TableCache::tableInfo($tableCode, ['id', 'class_id']);
            $tableId = $tableInfo['id'];
            //判断是开的是否是今天的第一期
            if($baccaratNumber!==self::getFirstNumberTable($tableCode)) {
                $betData = UserBet::where([
                    'round_id' => $baccaratNumber,
                    'table_id' => $tableId,
                    'bet_status' => HandlerConf::BET_NO,
                ])->select(['id', 'bet_code','is_commission_free', 'round_id','game_play', 'bet', 'user_id', 'sn'])
                    ->get();
                //没有投注的用户 直接更改状态
                if ($betData->isEmpty()) {
                    self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
                    return 'SUCCESS';
                }
                $betData=$betData->toArray();
            }else{
                $numbers=$this->openGameResultAndFirstRound($baccaratNumber,$tableCode);
                console()->info('当前开奖的局数'.Json::encode($numbers));
                $betData=UserBet::whereIn('round_id',array_unique(array_values($numbers)))->where([
                    'table_id' => $tableId,
                    'bet_status' => HandlerConf::BET_NO,
                ])
                    ->select(['id', 'bet_code','is_commission_free','round_id', 'game_play', 'bet', 'user_id', 'sn'])
                    ->get();
                //为空当前期肯定是需要开的把当前期标识为已经开奖 为空说明前一天的最后一期也是空的
                if ($betData->isEmpty()){
                    self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
                    return 'SUCCESS';
                }
                $betData=$betData->toArray();
                $this->updateSecondNumber($betData,$numbers,$insertData,$tableCode,$tableId);
            }
            redis()->set('open_result_'.$tableCode,json_encode(['r_id'=>$baccaratNumber,'six'=>$isSix,'time'=>time(),'org_data'=>$originalData]),60);
            $betData = array_chunk($betData, self::OPEN_LOTTERY);
            $rateCollection = $ratio;
            $tie            = $bonusResult[HandlerConf::BONUS_SAME_POINTER_FIELD];
            $parallel       = new Parallel(count($betData));
            foreach ($betData as $key => $bets) {
                $parallel->add(function () use ($bets,$tigerRatioField,$isSix,$bankerNumber, $rateCollection, $bonusResult, $originalData,$tableCode,$tie) {
                    foreach ($bets as $bet) {
                        $newBonusResult = $bonusResult;
                        try {
                            //取出玩法对应的赔率
                            $newBonusResult=Helper::HandlerBet($bet,$newBonusResult);
                            $relationMapping = HandlerConf::DEFAULT_BONUS_BETS[$bet['game_play']];
                            $bonusPlay = [];
                            console()->info('当前的开奖信息'.Json::encode($newBonusResult));
                            //去除当前玩法未中奖的玩儿法
                            foreach ($relationMapping as $value) {
                                if (
                                    !isset($newBonusResult[$value])
                                    ||
                                    $newBonusResult[$value]==self::DEFAULT_BONUS
                                ) continue;
                                $bonusPlay[$newBonusResult[$value]]  = $newBonusResult[$value];
                            }
                            if (empty($bonusPlay)) { //当前对应的赔率都没中奖 即使买了这个玩法也是没中奖
                                //和局没有中奖退款庄闲
                                if($tie==HandlerConf::BONUS_SAME_POINTER_FIELD && in_array($bet['game_play'], HandlerConf::ONLY_TIE_REFUND)){
                                    event(new LotteryRefundBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }else{
                                    event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => self::DEFAULT_BONUS,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                }
                            } else {
                                //当前的玩法 庄的玩法有几种不能同时存在
                                $ratioData = []; //改成了数据组
                                $betCode = self::DEFAULT_BONUS; //上面已经去除未中奖的玩儿法
                                foreach ($bonusPlay as $bonusRatio) {
                                    $ratioData = $rateCollection[$bonusRatio];
                                    $betCode = $bonusRatio;
                                }
                                //如果ratio等于0 说明当前的赔率桌台没有开
                                if (empty($ratioData)) {
                                    event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => $betCode,
                                        'game_sn' => $bet['sn'],
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                } else {
                                    $ratioLottery=self::getTigerRatio($ratioData,$betCode,$tigerRatioField);
                                    event(new LotteryBonusEvent([
                                        'ratio' => $ratioLottery,
                                        'is_banker_six'=>$isSix,
                                        'is_commission'=>$bet['is_commission_free'],
                                        'banker_number'=>$bankerNumber,
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_code' => $betCode,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }
                            }
                        } catch (Throwable $exception) {
                            console()->info('openGameResult-bonus ---' . json_encode([
                                    'error' => $exception->getMessage(),
                                    'file' => $exception->getFile(),
                                    'line' => $exception->getLine(),
                                    'data' => $bet,
                                    'trace'=>$exception->getTraceAsString(),
                                ]));
                        }
                    }
                }, $key . '_bets');
            }
            //开奖等待开完
            $parallel->wait();
            self::updateGetResultData($baccaratNumber, $tableCode, HandlerConf::RESULT_BET_YES);
            return 'SUCCESS';
        } catch (Throwable $exception) {
            console()->info('openGameResult-Error ---' . json_encode([
                    'error' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace'=>$exception->getTraceAsString(),
                ]));
            return 'FAIL';
        }
    }

    /**
     * @param $ratioData
     * @param $betCode
     * @param $tigerRatioField
     * @return float
     */
    private static function getTigerRatio($ratioData,$betCode,$tigerRatioField):float
    {   $field=HandlerConf::RATIO_SMALL_FIELD;
        if($betCode==HandlerConf::TIGER_POKER_SIX){
            $field = $tigerRatioField[HandlerConf::TIGER_POKER_RATIO_FILED];
        }
        if($betCode==HandlerConf::TIGER_PAIR){
            $field = $tigerRatioField[HandlerConf::TIGER_PAIR_RATIO_FIELD];
        }
        return  floatval($ratioData[$field]??0);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function updateLastDayGetResultData($numbers, $tableCode): void
    {
        if(!isset($numbers['lastDay'])) return ;
        $roundId = $numbers['lastDay'];
        self::updateGetResultData($roundId, $tableCode, HandlerConf::RESULT_BET_YES);
    }


    private function  updateSecondNumber($betData,$numbers,$insertData,$tableCode,$tableId): void
    {
        go(function ()use($betData,$numbers,$insertData,$tableCode,$tableId){
            try {
                if (!isset($numbers['lastDay'])) return;
                $roundId = $numbers['lastDay'];
                $roundIdCollection=array_unique(array_column($betData, 'round_id'));
                if (in_array($roundId,$roundIdCollection)) { //如果有下注的用户就更新当前的期号开奖结果
                    unset(
                        $insertData['is_finish'],
                        $insertData['round_id'],
                        $insertData['is_first_round'],
                    );
                    //标志已经开奖
                    $insertData['is_bonus']=HandlerConf::RESULT_BET_YES;
                    $result = GameResult::where([
                        'round_id' => $roundId,
                        'table_code' => $tableCode
                    ])->update($insertData);
                    console()->info('updateSecondNumber ---' . json_encode([
                        'data' => $insertData,
                        'last_round' => $roundId,
                        'result' => $result
                    ]));
                }
            }catch (Throwable $exception){
                console()->info('updateSecondNumber ---' . json_encode([
                    'error' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace'=>$exception->getTraceAsString(),
                ]));
            }
        });

    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function handOpenGame($data,$jackPot,$ratio): array
    {

        try {
            $bonusResult = $jackPot;
            $rateCollection = $ratio;
            $tableInfo = TableCache::tableInfo($data['table_id'], ['id', 'class_id']);
            $tableCode= $data['table_id'];
            $betData = UserBet::where([
                'round_id' => $data['bureau_number'],
                'table_id' => $tableInfo['id'],
                'bet_status' => HandlerConf::BET_NO,
            ])->select(['id', 'bet_code', 'round_id','game_play', 'bet', 'user_id', 'sn'])->get();
            if ($betData->isEmpty()){
                self::updateGetResultData($data['bureau_number'], $data['table_id'], HandlerConf::RESULT_BET_YES);
                return [];
            }
            $betData = array_chunk($betData->toArray(), self::OPEN_LOTTERY);
            $parallel = new Parallel(count($betData));
            $originalData = Json::encode($data);
            $tie      = $bonusResult[HandlerConf::BONUS_SAME_POINTER_FIELD];
            foreach ($betData as $key => $bets) {
                $parallel->add(function () use ($bets, $rateCollection, $bonusResult, $originalData,$tableCode,$tie) {
                    foreach ($bets as $bet) {
                        try {
                            //取出玩法对应的赔率
                            $relationMapping = HandlerConf::DEFAULT_BONUS_BETS[$bet['game_play']];
                            $bonusPlay = [];
                            //去除当前玩法未中奖的玩儿法
                            foreach ($relationMapping as $value) {
                                if (
                                    !isset($bonusResult[$value])
                                    ||
                                    $bonusResult[$value]==self::DEFAULT_BONUS
                                ) continue;
                                $bonusPlay[$bonusResult[$value]]  = $bonusResult[$value];
                            }
                            if (empty($bonusPlay)) { //当前对应的赔率都没中奖 即使买了这个玩法也是没中奖
                                //和局没有中奖退款庄闲
                                if($tie==HandlerConf::BONUS_SAME_POINTER_FIELD && in_array($bet['game_play'], HandlerConf::ONLY_TIE_REFUND)){

                                   echo '和局退款 bet:'.$bet['id'],PHP_EOL;
                                   event(new LotteryRefundBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }else{
                                    echo '未中奖 bet:'.$bet['id'],PHP_EOL;
                                    event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => self::DEFAULT_BONUS,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                }
                            } else {
                                //当前的玩法 庄的玩法有几种不能同时存在
                                $ratioData = 0;
                                $betCode = self::DEFAULT_BONUS; //上面已经去除未中奖的玩儿法
                                foreach ($bonusPlay as $bonusRatio) {
                                    $ratioData = $rateCollection[$bonusRatio];
                                    $betCode = $bonusRatio;
                                }
                                //如果ratio等于0 说明当前的赔率桌台没有开
                                if ($ratioData == 0) {
                                   event(new LotteryNoBonusEvent([
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'bet_code' => $betCode,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'id' => $bet['id'],
                                    ]));
                                } else {
                                    echo '中奖 bet:'.$bet['id'].' betCode:'.$betCode.' ratio:'.$ratioData,PHP_EOL;
                                    event(new LotteryBonusEvent([
                                        'ratio' => $ratioData,
                                        'bet' => $bet['bet'],
                                        'original_data' => $originalData,
                                        'id' => $bet['id'],
                                        'bet_code' => $betCode,
                                        'bet_status' => HandlerConf::BET_AUTO,
                                        'uid' => $bet['user_id'],
                                        'game_sn' => $bet['sn'],
                                        'game_play'=>$bet['game_play'],
                                        'table_code'=>$tableCode,
                                    ]));
                                }
                            }
                        } catch (Throwable $exception) {
                            console()->info('openGameResult-bonus ---' . json_encode([
                                'error' => $exception->getMessage(),
                                'file' => $exception->getFile(),
                                'line' => $exception->getLine(),
                                'data' => $bet,
                                'trace'=>$exception->getTraceAsString(),
                            ]));
                        }
                    }
                }, $key . '_bets');
            }
            $waitResult = $parallel->wait();
            self::updateGetResultData($data['bureau_number'], $data['table_id'], HandlerConf::RESULT_BET_YES);
            return $waitResult;
        } catch (Throwable $exception) {
            var_dump($exception->getMessage(), $exception->getFile(), $exception->getLine());
            console()->info('handOpenGame ---' . json_encode([
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]));
            return [];
        }
    }


    public function openTableNotify(): void
    {
        if(!Time::openTableNotify()) return ;
        //改成1第二天才能进行下一个轮回
        Table::where('status',1)->update(['is_stop'=>1]);
    }

    public function checkHaveBets($baccaratNumber, $tableId): bool
    {
        return UserBet::where([
                'round_id' => $baccaratNumber,
                'table_id' => $tableId,
                'bet_status' => HandlerConf::BET_NO,
            ])->count() <= 0;

    }

    private function updateIsFinish($baccaratNumber, $tableId): void
    {
        $this->model::where([
            'round_id' => $baccaratNumber,
            'table_id' => $tableId,
        ])->update([
            'is_finish' => 1,
        ]);
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function  notifyOpenOrClose($data):void
    {
        if(isset($data[HandlerConf::NOTIFY_TABLE_CLOSE])){
            event(new CloseTableNotifyEvent($data));
            return ;
        }
        if(isset($data[HandlerConf::NOTIFY_TABLE_OPEN])){
            event(new OpenTableNotifyEvent($data));
            return ;
        }
    }

    public function getBankerPlayerWinner($table): array
    {
        $id = GameResult::where([
            'table_code' => $table,
            'is_finish' => 1,
            'is_change_shoe' => 1,
        ])->orderBy('id', 'desc')
            ->limit(1)
            ->value('id');
        //有待优化
        if (!empty($id)) {
            $result = GameResult::query()
                ->where('id', '>', $id)
                ->where([
                    'table_code' => $table,
                    'is_finish' => 1,
                ])
                ->groupBy('original_win')
                ->select([
                    Db::raw('count(id) as total'),
                    'original_win',
                ])->get();
            return empty($result) ? HandlerConf::BANKER_PLAYER_WINNER_MAP : HandlerConf::getFieldBankerPlayer($result->toArray());
        }
        return HandlerConf::BANKER_PLAYER_WINNER_MAP;
    }


    /**
     * @param $table
     * @return string
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function getNextNumber($table): string
    {
        try {
            //写法的的改一下
            $firstNumberId = self::getFirstNumberId($table, self::getFirstNumberTable($table));
            $result = GameResult::where([
                'table_code' => $table,
            ])->where('id', '>=', $firstNumberId)
                ->where('is_finish', -1)
                ->where('is_opening', 1)
                ->orderBy('id','desc')
                ->limit(1)
                ->value('round_id');
            return is_null($result) ? '' : $result;
        } catch (Throwable $exception) {
            console()->info('getNextNumber ---' . json_encode([
                'error' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]));
            return '';
        }
    }


    /**
     * @param string $table
     * @param string $roundId
     * @param array $data
     * @param array $computedNumber
     * @return bool
     */
    public function updateQJHRound(string $table,string $roundId,array $data,array $computedNumber):bool
    {
        go(function ()use($table,$roundId,$data,$computedNumber){
            if(isset($computedNumber['is_change']) && $computedNumber['is_change']){
                $result=$this->QJHSpecialHandler($table,$roundId,$data,$computedNumber);
            }else{
                $result=$this->QJHNormalHandler($table,$roundId,$data);
            }
            return $result;
        });
        return true;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function  QJHSpecialHandler($table, $roundId, $data, $computedNumber):bool
    {
        $count   =count($computedNumber['round_id']);
        $number  =0;
        $rounds  =$computedNumber['round_id'];
        $lastRoundId=$roundId;
        do{
            $id =KkGameResult::where('table_code',$table)
                ->where('round_id',$roundId)
                ->value('id');
            if($number<$count){
                $lastRoundId=$roundId;
                //等于的时候这里是取不到值的
                $otherRoundId=$rounds[$number];
                $time=time();
                $updateData=[
                    'other_round_id'=>$otherRoundId,
                    'is_finish'=>1,
                    'is_opening'=>1,
                    'opening_time'=>$time,
                    'end_time'=>$time
                ];
            }else{
                $otherRoundId=$data['GameNo'];
                $time=time()+$data['TimingBet'];
                $updateData=[
                    'other_round_id'=>$otherRoundId,
                    'opening_time'=>$time,
                    'start_time'=>strval(time())
                ];
                $beforeData['round_id']=$lastRoundId;
                $this->QJHTimer($table,$roundId,$data,$beforeData);
//                $this->QJHGoodNotice($table,$roundId,$data,$beforeData);
            }
            $result=KkGameResult::where('id',$id)
                ->where('table_code',$table)
                ->update($updateData);
            console()->info('start-special-data'.Json::encode([
                    'id'=>$id,
                    'result'=>$result,
                ]));
            if($number<$count) {
                $nextRound = KkGameResult::where('id', '>', $id)
                    ->where('table_code', $table)
                    ->where('is_finish', -1)
                    ->limit(1)
                    ->first(['round_id', 'id']);
                $nextRound = $nextRound->toArray();
                $result = KkGameResult::where('id', $nextRound['id'])
                    ->where('table_code', $table)
                    ->update([
                        'is_opening' => 1,
                        'opening_time' => strval($time),
                        'start_time' => strval($time),
                    ]);
                console()->info('start-special-data-01' . Json::encode([
                        'data' => $nextRound,
                        'result' => $result,
                    ]));
                $roundId = $nextRound['round_id'];
            }
            //不需要考虑跨天,应为跨天那边提现生成is_open=1
            $number++;
        }while($number<=$count);
        return  true;
    }


    /**
     * 正常情况下直接修改
     * @param $table
     * @param $roundId
     * @param $data
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function QJHNormalHandler($table,$roundId,$data): bool
    {
        try {
            $time = time();
            // TimingBet在过来前，已经减少了3秒，实际延长3秒下注时间
            $plusTime=$data['TimingBet']+6;
            $updateId = KkGameResult::where([
                'table_code' => $table,
                'round_id' => $roundId
            ])->update([
                'is_opening' => 1,
                'start_time' => $time,
                'opening_time' => $time + $plusTime,
                'other_round_id' => $data['GameNo']
            ]);
            console()->info('start-bet参数-05当前更改时间的值:'.Json::encode([
                    'time'=>$time,
                    'updateId'=>$updateId,
                    'opening_time'=>$time + $plusTime
                ]));
            try {
                redis()->set('round_get_' . $table,
                    json_encode([
                        'start_time' => $time,
                        'round_id' => $roundId,
                        'opening_time' => $time + $plusTime,
                        'table_code' => $table
                    ]),120);
            }catch (Exception $e){
            }
            $beforeData = $this->QJHBeforeAndNow($table, $roundId);
            $this->QJHGoodNotice($table,$roundId,$data,$beforeData);
            $this->QJHTimer($table,$roundId,$data,$beforeData);
            QianJinHuiCache::setOpenStartAndStop(
                $roundId,
                $data['GameNo'],
                $table,
                'start'
            );
            return (bool)$updateId;
        }catch (Exception|Throwable $e){
            console()->info('更改该局数据开奖信息失败:'.Json::encode([
                    'msg'=>$e->getMessage(),
                    'line'=>$e->getLine(),
                    'file'=>$e->getFile(),
                ]));
            QianJinHuiCache::delStartAndStop(
                $roundId,
                $data['GameNo'],
                $table,
            );
            return false;
        }

    }


    public function QJHGoodNotice($table,$roundId,$data,$beforeData): void
    {
        go(function ()use($table,$roundId,$data,$beforeData){
            try {
                $tableId = substr($roundId, 0, 4);
                $tableInfo = Table::where('code', $tableId)->first();
                if (empty($tableInfo) || $tableInfo['status'] != 1) {
                    return;
                }
                $noticeGood = container()->get(RobotService::class)->getGoodNoticeData($roundId);
                console()->info('goodNotice:'.Json::encode($noticeGood));
                if(empty($noticeGood)) return ;
                container()->get(WebWsService::class)->sendBaccarat('good_road_notice', [
                    'table_id' => $tableId,
                    'time' => $data['TimingBet'],
                    'notice' => $noticeGood,
                    'play_list'=>TableCache::getPlayExplain($tableId,[
                        'banker_winner',
                        'player_winner',
                    ]),
                ]);
            }catch (Exception|Throwable $e){
                console()->info('QJHGoodNotice[error]:'.Json::encode([
                      'msg'=>$e->getMessage(),
                      'file'=>$e->getFile(),
                      'line'=>$e->getLine(),
                      'argus'=>func_get_args(),
                    ]));
            }
        });
    }

    public function QJHTimer($table,$roundId,$data,$beforeData): void
    {
        go(function ()use($table,$roundId,$data,$beforeData){
            console()->info('start-bet参数-07当前更改时间的值:'.Json::encode([
                 'table'=>$table,
                  'round_id'=>$roundId,
                  'data'=>$data,
                  '$beforeData'=>$beforeData
             ]));
            $timer = null;
            $initTime    = intval($data['TimingBet']);
            console()->info('start-bet参数-07当前更改时间的值:'.Json::encode([
                 'time'=>$initTime,
                ]));
            $timer=Timer::tick(1000,function ()use(&$timer, &$initTime,$table,$roundId,$beforeData) {
                try {
                    //当前的局的上一局
                    $nextData = [];
                    $nextData['round_id'] = $roundId;
                    $nextData['time'] = $initTime;
                    $nextData['table_code'] = $table;
                    $nextData['normal_bet'] = true;
                    $nextData['now_round'] = $beforeData['round_id'];
                    console()->info('start-bet参数-08当前更改时间的值'.Json::encode([
                         '$nextData'=>$nextData
                    ]));
                    //提前通知
                    $userCollection = array_filter(array_keys(WebWsCache::getTableUser($table)));
                    unset($nextData['id']);
                    !empty($userCollection) && container()->get(WebWsService::class)->sendTableMsg(
                        $table,
                        'open_timer'
                        , $nextData);
                    GoodNoticeCache::changeGoodNoticeStatus($table, 'start',$initTime);
                    $initTime--;
                    if ($initTime < 0) {
                        $timer && Timer::clear($timer);
                        GoodNoticeCache::deleteGoodNotice($table); //删除当前期的好路提示
                    }
                }catch (Exception |Throwable $e){
                    console()->info('倒计时出错误:'.Json::encode([
                        'message'=>$e->getMessage(),
                        'file'=>$e->getFile(),
                        'line'=>$e->getLine(),
                        'table'=>$table,
                        'round_id'=>$roundId,
                    ]));
                }
            });
        });
    }


    /**
     * @param $table
     * @param $roundId
     * @return array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function QJHBeforeAndNow($table,$roundId):array
    {
        $next = GameResult::where('round_id', $roundId)
            ->where('table_code',$table)
            ->where('is_finish', -1)
            ->first(['round_id', 'id']);
        $nextData =$next->toArray();
        console()->info('start-bet参数-06当前更改时间的值:'.Json::encode($nextData));
        $nowAlreadyOpen=GameResult::where('id','<',$nextData['id'])
            ->where('table_code',$table)
            ->where('is_finish',1)
            ->whereNotNull('original_data')
            ->limit(1)
            ->orderBy('id','desc')
            ->first(['round_id', 'id']);
        console()->info('start-bet参数-06当前更改时间的值:'.Json::encode([
            'nextData'=>$nextData,
            'nowAlreadyOpen'=>$nowAlreadyOpen->toArray(),
        ]));
       return  !empty($nowAlreadyOpen)?$nowAlreadyOpen->toArray():$nextData;
    }


    /**
     * @param $table
     * @param $roundId
     * @param $data
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function QJHStopRound($table,$roundId,$data):bool{
        $condition=[
            'table_code'=>$table,
            'round_id'=>$roundId,
            'is_finish'=>-1,
            'other_round_id'=>$data['GameNo'],
            'is_opening'=>1,
        ];
        console()->info('start-bet-stop-03'.Json::encode([
                'roundNumber'=>$roundId,
                'table'=>$table,
                'data'=>$data,
                'condition'=>$condition,
            ]));
        $id=KkGameResult::where($condition)
            ->value('id');
        if(empty($id)){
            console()->info('抱歉开奖局数不存在:'.Json::encode($condition));
            return false;
        }else{
            $result=KkGameResult::where($condition)->update(['end_time'=>time()]);
            console()->info('start-bet-stop-03'.Json::encode([
                    'roundNumber'=>$roundId,
                    'table'=>$table,
                    'data'=>$data,
                    'condition'=>$condition,
                    'update_result'=>$result,
                ]));
        }
        return  QianJinHuiCache::setOpenStartAndStop($roundId,$data['GameNo'],$table,'stop');
    }


    /**
     * @param $table
     * @param $data
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function QJHChangeStatus($table, $data): bool
    {
        $state=$data['State'];
        console()->info('当前的数据'.Json::encode([
                'state'=>$state,
                'params'=>func_get_args()
            ]));
        match ($state){
            1,3=>$result=$this->QJHStopTable($table,$state,$data),
            2=>$result=$this->QJHStartTable($table,$data),
            4=>$result=$this->QJHChangeShoeTable($table,$data),
        };
        return $result;
    }

    /**
     * @param $table
     * @param $data
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function QJHStartTable($table,$data): bool
    {
        try {
            $result = KkTable::where('code', $table)->update([
                'status' => 1,
            ]);
            // 更新缓存
            TableCache::delTableInfo($table);
            //推送换靴的消息 清空路图
            container()->get(WebWsService::class)->sendBaccarat(WebWsService::WBE_EVENT_CHANGE_SHOE, [
                'change_round' => true,
                'third' => true,
                'table_code' => $table,
            ]);
            console()->info('当前的开启桌台'.Json::encode([
                'result' => $result,
                'table' => $table,
                'data' => $data,
            ]));
            return (bool) $result;
        }catch (Exception | Throwable $e){
            console()->info('开始游戏错误:'.Json::encode([
                    'msg'=>$e->getMessage(),
                    'line'=>$e->getLine(),
                    'file'=>$e->getFile(),
                ]));
            return false;
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function QJHStopTable($table, $state, $data): bool
    {
        try {
            $statusMapping = [
                1 => 0,
                3 => 2,
            ];
            $status = $statusMapping[$state];
            $result = KkTable::where('code', $table)->update([
                'status' => $status,
            ]);
            // 更新缓存
            TableCache::delTableInfo($table);
            console()->info('当前桌台状态更改' . Json::encode([
                    'changeStatus' => $status,
                    'result' => $result,
                    'data' => $data,
                ]));
            //关闭桌台这个数据格式的改一下
            container()->get(WebWsService::class)->sendBaccarat('close_table_notify', [
                'table_id' => $table,
                'third' => true,
                'notify_table_status' => $statusMapping,
                'notify_table_close' => true
            ]);
            return (bool)$result;
        }catch (Exception | Throwable $e){
            console()->info('停止游戏错误:'.Json::encode([
                    'msg'=>$e->getMessage(),
                    'line'=>$e->getLine(),
                    'file'=>$e->getFile(),
                ]));
            return false;
        }
    }


    /**
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function QJHChangeShoeTable($table, $data): bool
    {
        try {
            //给当前局打上换靴的标签并且 给前端发送清空路图的标识
            $firstNumber = container()->get(GameResultService::class)->getFirstNumberTable($table);
            $id=KkGameResult::where('table_code',$table)
                ->where('is_change_shoe',1)
                ->orderBy('id','desc')
                ->limit(1)
                ->value('id');
            console()->info('当前换靴id'.Json::encode([
                'id'=>$id
            ]));
            if(empty($id)) $id=0;
            //最后一局开间的id
            console()->info('当前换靴id-01'.Json::encode([
                    'id'=>$id
                ]));
            $nowOpened=KkGameResult::where('id','>',$id)
               ->where('table_code',$table)
                ->whereNotNull('other_round_id')
                ->orderBy('id','desc')
                ->limit(1)
                ->first(['id','is_finish','round_id','other_round_id','original_data']);
            console()->info('当前换靴的数据'.Json::encode($nowOpened));
            if(empty($nowOpened)){
                $roundId = GameResult::where([
                    'table_code' => $table,
                    'is_finish' => 1,//
                ])->orderBy('id', 'desc')
                    ->limit(1)
                    ->value('round_id'); //当前开的局最后一局
            }else{
                $nowData=$nowOpened->toArray();
                $time=strval(time());
                $roundId=$nowData['round_id'];
                if(empty($nowData['original_data']) || $nowData['is_finish']==-1){
                    $updateResult=KkGameResult::where('id',$nowData['id'])
                        ->where('table_code',$table)
                        ->update([
                        'is_finish'=>1,
                        'end_time'=>$time,
                        'opening_time'=>$time,
                        'is_opening'=>1,
                        'is_stuck'=>2,
                        'is_change_shoe'=>1,
                    ]);
                    console()->info('空局修改结果'.Json::encode([
                          '$updateResult'=>$updateResult
                        ]));
                    $nextId=KkGameResult::where('id','>',$nowData['id'])
                        ->where('table_code',$table)
                        ->orderBy('id','asc')
                        ->limit(1)
                        ->value('id');
                    $nextUpdate=KkGameResult::where('id','=',$nextId)
                        ->where('table_code',$table)
                        ->update([
                        'start_time'=>$time,
                        'is_opening'=>1,
                        'opening_time'=>$time
                    ]);
                    console()->info('空局修下一局改结果'.Json::encode([
                            '$nextId'=>$nextId,
                            '$nextUpdate'=>$nextUpdate,
                            '$updateResult'=>$updateResult
                        ]));
                    $this->QJHRefund(['round_id'=>$roundId]);
                }
            }
            /*$number = BonusCache::getChangeShoeBonus($table);
            console()->info('当钱开奖的局号' . Json::encode(['number' => $number]));
            if (!$number) { //跨天ling
                $roundId = GameResult::where([
                    'table_code' => $table,
                    'is_finish' => 1,//
                ])->orderBy('id', 'desc')
                    ->limit(1)
                    ->value('round_id'); //当前开的局最后一局
            } else {
                $roundId = $number;
            }*/
            $changeTable = KkTable::where(['code' => $table])->update(['status' => 3]);
            // 更新缓存
            TableCache::delTableInfo($table);
            $init = container()->get(GameResultService::class)->isFinish($table);
            console()->info('当前的修改状态' . Json::encode([
                    'change_status' => $changeTable,
                    'init' => $init
                ]));
            if ($init <= 0) {
                //初始化第一靴
                GameResult::where([
                    'table_code' => $table,
                    'round_id' => $firstNumber,
                ])->update([
                    'is_opening' => 1,
                    'opening_time' => strval(time() + 2),
                ]);
            }
            console()->info('当前换靴的局号' . Json::encode([
                    'round_id' => $roundId,
                ]));
            $changeResult = GameResult::where([
                'table_code' => $table,
                'round_id' => $roundId,
            ])->update([
                'is_change_shoe' => 1,
            ]);
            console()->info('当前更改的结果是:' . Json::encode([
                    'changeResult' => $changeResult,
                ]));
            container()->get(WebWsService::class)->sendBaccarat(WebWsService::WEB_EVENT_SHUFFLE, [
                'is_shuffle' => true,
                'third' => true,
                'table_code' => $table,
            ]);
            return (bool)$changeResult;
        }catch (Exception | Throwable $e){
            console()->info('换靴错误:'.Json::encode([
                 'msg'=>$e->getMessage(),
                 'line'=>$e->getLine(),
                 'file'=>$e->getFile(),
            ]));
            return false;
        }
    }


    /**
     * @param $params
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function QJHRefund($params): void
    {
        try {
            container()->get(GameResultService::class)->manualRefund($params);
        }catch (Exception |Throwable $e){
            console()->info('千金汇退款失败:'.Json::encode([
                'msg'=>$e->getMessage(),
                 'file'=>$e->getFile(),
                 'line'=>$e->getLine(),
            ]));
        }

    }



    public function getTotalData($table): array
    {
        return $this->judgeIsBonus($table) ? HandlerConf::TOTAL_DATA : $this->HandleTotalData($table, self::getChangeShoeId($table));
    }

    public function judgeIsBonus($table): bool
    {
        return GameResult::where([
                'table_code' => $table,
                'is_finish' => 1,
            ])->count() <= 0;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function getLastId($table): array
    {
        $firstNumberId = self::getFirstNumberId($table, self::getFirstNumberTable($table));
        $id = GameResult::where([
            'table_code' => $table,
            'is_finish' => 1,
            'is_change_shoe' => 1,
        ])->where('id', '>=', $firstNumberId)->orderBy('id', 'desc')
            ->limit(1)
            ->value('id');
        //echo "换鞋之后的id为{$id}", PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL;
        if (!is_null($id) && intval($id) > 0) {
            return [true, intval($id)];
        } else {
            $id = GameResult::where([
                'table_code' => $table,
            ])->where('id', '>=', $firstNumberId)
                ->orderBy('id')
                ->limit(1)->value('id');
            //echo "没有换鞋的id为{$id}", PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL;
            return [false, intval($id)];
        }
    }

    public static function getFirstNumberTable($tableCode): string
    {
        $year = date('y');
        $month = date('n');
        $day = date('d');
        return $tableCode . $year . self::MONTHS[$month] . str_pad($day, 2, '0', STR_PAD_LEFT) . str_pad('1', 4, '0', STR_PAD_LEFT);
    }


    public function    isFinish($table):int{
        return intval( GameResult::where([
            'table_code'=>$table,
            'is_finish'=>1,
        ])->limit(1)->orderBy('id','desc')->value('id'));
    }

    /**
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     * @throws ContainerExceptionInterface
     */
    private static function getFirstNumberId($tableCode, $firstNumber): string
    {
        //获取当天的第一期
        $id = GameResult::where([
            'table_code' => $tableCode,
            'round_id' => $firstNumber,
        ])->value('id');
        if (empty($id)) {
            $tableInfo = TableCache::tableInfo($tableCode);
            //TODO 生成的时候是可以不等全部生成完 生成第一期后就可以返回了
            container()->get(GameResultService::class)->generateSingleNumber($tableCode, $tableInfo);
            $id = GameResult::where([
                'table_code' => $tableCode,
                'round_id' => $firstNumber,
            ])->value('id');
        }
        return $id;
    }

    public function HandleTotalData($table, $changeShoeStr): array
    {
        [$changeShoe, $id] = $changeShoeStr;
        if (empty($id)) return HandlerConf::TOTAL_DATA;
        $parallel = new Parallel(4);
        $parallel->add(function () use ($table, $id, $changeShoe) {
            $total = GameResult::query()->where([
                'table_code' => $table,
                'is_finish' => 1,
                'is_opening' => 1,
            ])->where('original_data','<>','')
              ->where('id', self::changeShoeJudge($changeShoe), $id)->groupBy('which_win')->select([
                    Db::raw('count(id) as total'),
                    'which_win',
              ])->get();
            return $total->isEmpty() ? [] : $total->toArray();
        }, 'other');
        $parallel->add(function () use ($table, $id, $changeShoe) {
            return GameResult::query()->where([
                'table_code' => $table,
                'is_finish' => 1,
            ])->where('id', self::changeShoeJudge($changeShoe), $id)
                ->where('original_data','<>','')
                ->where('player_pair', '<>', 0)
                ->count();
        }, 'player_pair');
        $parallel->add(function () use ($table, $id, $changeShoe) {
            return GameResult::query()->where([
                'table_code' => $table,
                'is_finish' => 1,
            ]) ->where('original_data','<>','')
                ->where('id', self::changeShoeJudge($changeShoe), $id)
                ->where('banker_pair', '<>', 0)
                ->count();
        }, 'banker_pair');
        $parallel->add(function () use ($table, $id, $changeShoe) {
            return GameResult::query()->where([
                'table_code' => $table,
                'is_finish' => 1,
            ]) ->where('original_data','<>','')
                ->where('id', self::changeShoeJudge($changeShoe), $id)
                ->count();
        }, 'total');
        $waitResult = $parallel->wait();
        return $this->handlerResult($waitResult);
    }


    public function handlerResult($waitData): array
    {
        $returnData = HandlerConf::TOTAL_DATA;
        foreach ($waitData['other'] as $value) {
            $returnData[HandlerConf::WINNER_RELATION[$value['which_win']]] = $value['total'];
        }
        $returnData['player_pair'] = $waitData['player_pair'];
        $returnData['banker_pair'] = $waitData['banker_pair'];
        $returnData['total'] = $waitData['total'];
        return $returnData;
    }

    /**
     * @param Builder $query
     * @param array $params
     * @return Builder
     */
    public function handleSearch(Builder $query, array $params): Builder
    {
        if (isset($params['table_code']) && !empty($params['table_code'])) {
            $query->where('table_code', $params['table_code']);
        }
        if (isset($params['round_id']) && !empty($params['round_id'])) {
            $query->where('round_id', $params['round_id']);
        }
        if (isset($params['is_finish']) && !empty($params['round_id'])) {
            $query->where('is_finish', $params['is_finish']);
        }
        if (isset($params['is_bonus']) && $params['is_bonus'] !== '') {
            $query->where('is_bonus', $params['is_bonus']);
        }
        if (isset($params['other_round_id']) && $params['other_round_id'] !== '') {
            $query->where('other_round_id', $params['other_round_id']);
        }
        if (isset($params['created_at']) && $params['created_at'] !== '') {
            $query->whereBetween('created_at', [$params['created_at'][0] . ' 00:00:00', $params['created_at'][1] . ' 23:59:59']);
        }
        return $query;
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function GetNotOpenHistory():array{
        $tableCollection=Table::where('status',1)->pluck('code');
        foreach ($tableCollection as $table){
            $lastOpenId = GameResult::where(['is_finish'=>1])
                ->where('table_code',$table)
                ->orderBy('id','desc')
                ->limit(1)->value('id');
            if(empty($lastOpenId)) continue;
            $data       = GameResult::where('id','<=',$lastOpenId)
                ->where('is_finish',-1)
                ->where('table_code',$table)
                ->where('is_check_open',0)
                ->select(['table_code','round_id'])->get();
            if(empty($data)) continue;
            NotifyProxy::historyGameResult($table,array_column($data->toArray(),'round_id'));
        }
        return [];
    }

    /**
     *
     * @param $data
     * @return void
     */
    public function updateHistory($data): void
    {
        go(function ()use($data){
            try {
                $tableCode = $data['table_code'];
                $data = $data['data'];
                //这里可以优化成yield
                foreach ($data as $value) {
                    if (empty($value['bureau_result'])) {
                         $result=GameResult::where([
                             'round_id'=>$value['bureau_number'],
                             'table_code'=>$tableCode,
                         ])->update([
                             'is_check_open'=>1,
                         ]);
                         echo '当前的结果为空'.$value['bureau_number'].'result:'.$result, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL, PHP_EOL;
                    } else {
                        $notifyData=Json::decode($value['origin_data']);
                        unset($notifyData['help_banker_poker_info'],$notifyData['help_paler_poker_info'],$notifyData['binary'],$notifyData['hex'],$notifyData['winner_pair'],$notifyData['accept_micro'],$notifyData['poker_message_type'],$notifyData['type'],$notifyData['winner']);
                        GameResult::where([
                            'round_id'=>$value['bureau_number'],
                            'table_code'=>$tableCode,
                        ])->update([
                            'is_check_open'=>1,
                            'is_finish'=>1,
                            'is_opening'=>1,
                            'opening_time'=>$value['update_time'],
                            'which_win'=>self::handlerWhich($notifyData['banker_pointer'],$notifyData['player_pointer']),
                            'player_pair'=>self::handlerPlayerPair($notifyData['poker_info']['player']),
                            'banker_pair'=>self::handlerBankerPair($notifyData['poker_info']['banker']),
                            'original_data'=>Json::encode($notifyData),
                        ]);
                    }
                }
            }catch (Throwable $exception){
                console()->info('updateHistory ---' . json_encode([
                    'error' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace'=>$exception->getTraceAsString(),
                ]));
            }
        });
    }


    public static function judge($data):array{
        $data['which_win'] =self::handlerWhich($data['banker_pointer'],$data['player_pointer']);
        $data['player_pair'] =self::handlerPlayerPair($data['poker_info']['player']);
        $data['banker_pair'] =self::handlerBankerPair($data['poker_info']['banker']);
        return $data;
    }
    /**
     * @param $bankerPoint
     * @param $playerPoint
     * @return int
     */
    public static function handlerWhich($bankerPoint,$playerPoint):int{
        if($bankerPoint>$playerPoint){
            return 1;
        }elseif($bankerPoint<$playerPoint){
            return 2;
        }else{
            return 3;
        }
    }

    /**
     * @param $pokerBankerInfo
     * @return int
     */
    public static function handlerBankerPair($pokerBankerInfo): int
    {
        $rankData=array_column($pokerBankerInfo,'rank');
        $afterRankData=array_unique($rankData);
        return count($afterRankData)<count($rankData)?1:0;
    }

    /**
     * @param $pokerPlayerInfo
     * @return int
     */
    public static function handlerPlayerPair($pokerPlayerInfo): int
    {
        $rankData=array_column($pokerPlayerInfo,'rank');
        $afterRankData=array_unique($rankData);
        return count($afterRankData)<count($rankData)?1:0;
    }

    public function getNextRoundId(string  $tableCode):string{
        return GameResult::where([
            'table_code'=>$tableCode,
            'is_opening'=>1,
            'is_finish'=>-1,
        ])->orderBy('id','desc')
            ->limit(1)
            ->value('round_id');
    }

}