<?php

declare(strict_types=1);


use App\Common\Cache\BonusCache;
use App\Common\Cache\ChangeShoeCache;
use App\Common\Cache\TableCache;
use App\Common\Cache\UserCache;
use App\Common\Cache\WebWsCache;
use App\Common\Conf\HandlerConf;
use App\Common\HashTool\HashNotify\HashNotify;
use App\Common\Mapper\AgentMapper;
use App\Common\Mapper\GameResultMapper;
use App\Common\Mapper\RewardMapper;
use App\Common\Mapper\UserBetCountDayMapper;
use App\Common\Mapper\UserBetMapper;
use App\Common\Mapper\UserMoneyLogMapper;
use App\Common\Model\Agent\Agent;
use App\Common\Model\AgentStatistics;
use App\Common\Model\AgentTable;
use App\Common\Model\GameResult;
use App\Common\Model\Reward;
use App\Common\Model\SiteInfo;
use App\Common\Model\Table;
use App\Common\Model\User;
use App\Common\Model\UserBet;
use App\Common\QIanJinHui\Cache\QianJinHuiCache;
use App\Common\Utils\Helper;
use App\Common\Utils\NotifyProxy;
use App\Common\Utils\Time;
use App\Model\RobotBet;
use App\System\Service\SystemAppService;
use Aws\S3\S3Client;
use Hyperf\Codec\Json;
use Hyperf\Context\Context;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Di\Container;
use Hyperf\Filesystem\FilesystemFactory;
use Hyperf\Stringable\Str;
use League\Flysystem\Filesystem;
use Mine\Abstracts\AbstractService;
use Mine\Exception\NormalStatusException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use phpseclib3\Crypt\EC\Formats\Signature\Raw;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use RedisException;

class BetService extends AbstractService
{
    /**
     * @var UserBetMapper
     */
    public $mapper;

    #[Inject]
    protected \App\Common\Service\LockService $lockService;

    protected $bonus = [
        '1' => 0.95,
        '2' => 1,
        '3' => 8,
        '4' => 11,
        '5' => 11,
        '6' => 12,
        '8' => 35,
        '9' => 4,
        '10' => 100,
        '11' => 12,
        '12' => 22,
        '13' => 50,
    ];

    public function __construct(UserBetMapper $mapper)
    {
        $this->mapper = $mapper;
    }

    public function userBetCountDay($date = '')
    {
        //检测 只要当前时间是小于12点一分内 就执行前一天的脚本
        $current_time = time();
        $target_time = strtotime(date('Y-m-d') . ' 00:20:00');
        if ($current_time < $target_time) {
            $date = Time::yesterday('Y-m-d');
            $moneyInfo = User::select([
                Db::raw('sum(money) as total_money'),
                'agent_id',
            ])->groupBy(['agent_id'])->get()->toArray();
            if (!empty($moneyInfo)) {
                $insert = [];
                foreach ($moneyInfo as $value) {
                    $insert[] = [
                        'agent_id' => $value['agent_id'],
                        'total_money' => $value['total_money'],
                        'date' => $date,
                    ];
                }
                AgentStatistics::insert($insert);
            }
        }
        $start_time = Time::parseDateToTimestamp($date);
        $end_time = Time::parseDateToTimestamp($date) + 86399;
        $data = UserBet::whereBetween('created_at', [$start_time, $end_time])
            ->whereIn('bet_status', [1, 2, 4, 5])
            ->select([
                Db::raw("'$date'  as date"),
                Db::raw('sum(if(bet_status NOT IN (4, 5),bet,0)) as bet'),
                Db::raw('sum(if(bet_status NOT IN (4, 5),bet+profit,0)) as win'),
                Db::raw('sum(if(bet_status NOT IN (4, 5),profit,0)) as profit'),
                Db::raw('sum(if(bet_status IN (4, 5),bet,0)) as refund_bet'),
                'user_id',
                'agent_id',
                'site_logo'
            ])
            ->groupBy(['user_id'])
            ->get()->toArray();
        if ($data) {
            $siteList = SiteInfo::query()
                ->select(['id', 'site_logo'])
                ->get()
                ->pluck('id', 'site_logo')
                ->toArray();
            foreach ($data as &$item) {
                $item['site_id'] = $siteList[$item['site_logo']] ?? 0;
                unset($item['site_logo']);
            }
            $filed = implode(',', array_keys($data[0]));
            $values = '';
            foreach ($data as $datum) {
                $values .= "('" . implode("','", array_values($datum)) . "'),";
            }
            $sql = "INSERT INTO kk_user_bet_count_day (" . $filed . ")values" . trim($values, ',') . "  ON DUPLICATE KEY UPDATE 
                `date` = VALUES(`date`),
                `agent_id` = VALUES(`agent_id`),
                `site_id` = VALUES(`site_id`),
                `user_id` = VALUES(`user_id`),
                `bet` = VALUES(`bet`),
                `win` = VALUES(`win`),
                `profit` = VALUES(`profit`),
                `refund_bet` = VALUES(`refund_bet`)
                ";
            $sql = rtrim($sql, ', ') . ';';
            Db::statement($sql, []);
        }
    }

    /**
     * 代理下注列表数据
     * @param $data
     * @return mixed[]
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function agentBets($params)
    {
        $params['begin_time'] = strtotime($params['begin_time']);
        $params['end_time'] = strtotime($params['end_time']);
        if ($params['begin_time'] + 3600 < $params['end_time']) {
            throw new NormalStatusException(\App\Common\Service\t('common.query_time_out_limit'));
        }
        if (\App\Common\Service\redis()->get('wait:settlement:end')) {
            sleep(5);
        }
        $params['agent_id'] = Context::get(\App\Common\Service\AgentService::AGENT_INFO)['id'];
        $field = ['kk_user_bet.game_number', 'kk_user_bet.shore_count', 'kk_user_bet.table_id', 'kk_user_bet.win_status', 'kk_user_bet.win', 'kk_user_bet.profit', 'kk_user_bet.bet', 'kk_user_bet.bet_status', 'kk_user_bet.created_at', 'kk_user_bet.updated_at', 'kk_user_bet.seat', 'kk_user_bet.ip', 'kk_user_bet.sn', 'kk_user_bet.account', 'kk_user_bet.round_id', 'kk_user_bet.table_code', 'kk_user_bet.game_play', 'kk_user_bet.original_data', 'kk_user_bet.odd', 'kk_user_bet.is_commission_free'];
        $params['agent_ids'] = [];
        if (isset($params['admin_id']) && $params['admin_id'] != 1000) {
            // 获取当前所有的下级agentId
            $params['agent_ids'] = \App\Common\Service\container()->get(AgentMapper::class)->getAgentIdsByAdminId($params['admin_id']);
        }
        $result = $this->mapper->getBetList($params, $field);
        if (!empty($result['items'])) {
            foreach ($result['items'] as &$value) {
                $value = (array)$value;
                $gamePlay = $value['game_play'];
                $value['game_play'] = HandlerConf::TG_TABLE_RULES_CLASSIFY_INFO[$value['game_play']];
                $value['banker'] = $value['player'] = '';   //防止投注了未开奖
                if (!empty($value['original_data'])) {
                    [$banker, $player] = GameResultMapper::getGetPokerInfo(json_decode($value['original_data'], true));
                    $value['banker'] = $banker;
                    $value['player'] = $player;
                }
                $value['created_at'] = date('Y-m-d H:i:s', intval($value['created_at']));
                $value['odds'] = BonusCache::getBonusRateInfoTwo('', $value['table_id']);
                //处理赔率问题
                if (in_array($gamePlay, [1, 6,9,11])) {
                    $targetAlias=[
                        1=>'庄',
                        6=>'super6',
                        9=>'老虎对',
                        11=>'老虎'
                    ];
                    $targetAliasBridge =$targetAlias[$gamePlay];
                    foreach ($value['odds'] as &$item) {
                        if ($item['alias'] == $targetAliasBridge) {
                            $item['platform_ratio'] = $value['odd'];
                        }
                    }
                }
            }
        }
        return $result;
    }

    /**
     * @param $params
     * @return array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function bet($params)
    {
        // 验证参数
        $this->validateParams($params);
        //增加桌锁  防止同一秒多个下注  防止限红查询不到
        $tableKey = 'table:bet:info' . $params['table_code'];
        if (\App\Common\Service\redis()->get($tableKey)) {
            sleep(1);
        } else {
            \App\Common\Service\redis()->set($tableKey, 1, 1);
        }
        $lockKey = 'bet:info:' . $params['user_id'];
        if ($this->lockService->lock($lockKey, 3)) {
            //检查桌号是否开启
            try {
                //平板修改状态 不会删除缓存
                $tableInfo = Table::where('code', $params['table_code'])->first();
                if (is_null($tableInfo) || $tableInfo['status'] != 1) {
                    throw new NormalStatusException(\App\Common\Service\t('common.table_not_open'), 201);
                }
                $tableInfo = $tableInfo->toArray();
                //检查局号
                $roundInfo = GameResult::query()
                    ->where([
                        'round_id' => $params['round_id'],
                        'table_code' => $params['table_code']
                    ])
                    ->first();
                if (!$roundInfo || $roundInfo['is_opening'] != 1) {
                    throw new NormalStatusException(\App\Common\Service\t('common.game_status_not_allowed_bet'));
                }
                $initRatio = BonusCache::getTableRatio($params['table_code'],$tableInfo['id']);
                if(empty($initRatio)){
                    throw new NormalStatusException(\App\Common\Service\t('common.ratio_cant_get'));
                }
                //检查是否超过投注时间   验证是否是千金汇桌台  验证是否下注方式不一样
                $time=time();
                if ($tableInfo['is_third'] == 1) {
                    // is_finish没有【0未结束】状态，只有【1已结束-1未开始】状态
                    if (!($roundInfo['is_finish'] == -1 && ($time< $roundInfo['opening_time']) && $roundInfo['start_time'] != '')) {
                        \App\Common\Service\logger()->info('当前的投注超出时间',[
                            '$time'=>$time,
                            '$roundInfo'=>$roundInfo,
                        ]);
                        throw new \Exception(\App\Common\Service\t('common.table_bet_time_over'));
                    }
                } else {
                    $freeTime = $tableInfo['betting_time'] - ($time - $roundInfo['opening_time']);
                    if ($freeTime < 0) {
                        \App\Common\Service\logger()->info('当前的投注超出时间1-2',[
                            '$time'=>$time,
                            '$roundInfo'=>$roundInfo,
                        ]);
                        throw new \Exception(\App\Common\Service\t('common.table_bet_time_over'));
                    }
                }
                $userInfo = User::where('id', \App\Common\Service\apiUser()->getId())->lockForUpdate()->first();
                $totalAmount = 0;
                $insertData = [];
                //查询在投注之前是否有下注
                $lastBetData = UserBet::where('round_id', $params['round_id'])->where('user_id', $userInfo['id'])->where('bet_status', 0)->select(['bet', 'game_play'])->get()->toArray();
                //检查玩法赔率
                $bonusRatio = BonusCache::getBonusRateInfoTwo('', $roundInfo['table_id']);
                $bonusRatioColumn = array_column($bonusRatio, null, 'code');
                $playTypes = array_flip(HandlerConf::GAME_RULES);
                //获取当前靴数 局号
                $shoreData = \App\Common\Service\container()->get(\App\Common\Service\TgService::class)->getSoreAndIssue($params['round_id']);
                $userMoney = strval($userInfo['money']);
                foreach ($params['chips'] as $key => $value) {
                    if (empty($value)) {
                        continue;
                    }
                    $sn = $params['round_id'] . '_' . Str::random(8);
                    //验证玩法是否有开启
                    if (!isset($bonusRatioColumn[$playTypes[$key]])) {
                        \App\Common\Service\logger()->error('注单1-6', [
                            'msg' => \App\Common\Service\t('common.gameplay_not_enabled_bets_cannot_placed'),
                            'params' => $params,
                            'bonus_ratio_column' => $bonusRatioColumn
                        ]);
                        throw new NormalStatusException(\App\Common\Service\t('common.gameplay_not_enabled_bets_cannot_placed'));
                    }
                    $amount = 0;
                    //处理玩法整体数据
                    foreach ($value as $k => $item) {
                        $amount += $k * $item;
                    }
                    $lastBetData[] = [
                        'bet' => $amount,
                        'game_play' => $key,
                    ];
                    $insertData[] = [
                        'sn' => $sn,
                        'account' => $userInfo['account'],
                        'user_id' => $userInfo['id'],
                        'agent_id' => $userInfo['agent_id'],
                        'class_id' => $roundInfo['class_id'],
                        'table_id' => $roundInfo['table_id'],
                        'table_code' => $roundInfo['table_code'],
                        'round_id' => $roundInfo['round_id'],
                        'start_time' => $roundInfo['start_time'],
                        'bet' => $amount,
                        'game_play' => $key,
                        'odd' => ($key == 1) && ($userInfo['is_commission_free'] == 1) ? 1 : $initRatio[$playTypes[$key]],
                        'site_logo' => $userInfo['site_logo'],
                        'details' => json_encode($params['chips']),
                        'ip' => Helper::getRealIp(),
                        'seat' => $params['seat'],//座位
                        'chips' => json_encode($value),//筹码];
                        'created_at' => time(),
                        'shore_count' => $shoreData['shore_count'],
                        'game_number' => $shoreData['issue'] + 1,
                        'is_commission_free' => ($key == 1) ? $userInfo['is_commission_free'] : 0, // 玩法【庄】才有免佣
                    ];
                    $totalAmount += $amount;
                    $beforeMoney = $userMoney;
                    $userMoney     = bcsub($userMoney , strval($amount),2);
                    $moneyLogs[]   = self::createLog($sn,$userInfo['id'],2,0-$amount,$beforeMoney,$userMoney,'现金投注');
                }
                if ($totalAmount <= 0) {
                    throw new NormalStatusException(\App\Common\Service\t('common.wrong_bet_amount'));
                }
                //检查余额，下注
                if ($userInfo['money'] < $totalAmount) {
                    throw new NormalStatusException(\App\Common\Service\t('common.money_not_enough'));
                }
                $agentTableInfo = AgentTable::where('agent_id', $userInfo['agent_id'])->where('site_logo', $userInfo['site_logo'])->where('table_code', $params['table_code'])->first();
                if (!empty($agentTableInfo) && !empty($agentTableInfo['public_red_limit_rules'])) {
                    $tableInfo['public_red_limit_rules'] = $agentTableInfo['public_red_limit_rules'];
                }
                if (!empty($agentTableInfo) && !empty($agentTableInfo['red_limit_rules'])) {
                    $tableInfo['red_limit_rules'] = $agentTableInfo['red_limit_rules'];
                }
                //验证是否超过个人投注限制
                $redLimitInfo = \App\Common\Service\container()->get(\App\Common\Service\TableService::class)->getRedLimitRules($tableInfo, $userInfo['id'])['public_red_limit_rules'];
                $this->getPlayAmountDealData($lastBetData, $redLimitInfo, 'self');
                //检查当前投注 是否大于本桌最大限制  去除当前的人 在上面已经加上
                $allBetInfo = UserBet::query()
                    ->select(['game_play', 'bet'])
                    ->where([
                        'agent_id' => $userInfo['agent_id'],
                        'site_logo' => $userInfo['site_logo'],
                        'table_code' => $params['table_code']
                    ])
                    ->where('round_id', $params['round_id'])
                    ->where('user_id', '<>', $params['user_id'])
                    ->where('bet_status', 0)
                    ->get()
                    ->toArray();
                //加上本次投注金额
                $allBetInfo = array_merge($allBetInfo, $lastBetData);
                //将所有玩法的金额进行组合
                $tableRules = json_decode($tableInfo['red_limit_rules'], true);
                $this->getPlayAmountDealData($allBetInfo, $tableRules, 'table');
                Db::beginTransaction();
                try {
                    $betResult = UserBet::insert($insertData);
                    $result    = $userInfo->decrement('money', $totalAmount);
                    $logResult = \App\Common\Service\container()->get(UserMoneyLogMapper::class)->insertAll($moneyLogs);
                    if ($result && $betResult && $logResult ) {
                        Db::commit();
                    } else {
                        Db::rollBack();
                    }
                } catch (\Exception $exception) {
                    Db::rollBack();
                    \App\Common\Service\logger()->error('注单1-10', [
                        'params' => $params,
                        'code' => $exception->getCode(),
                        'msg' => $exception->getMessage(),
                        'file' => $exception->getFile(),
                        'line' => $exception->getLine(),
                        'trace' => $exception->getTrace()
                    ]);
                    throw new NormalStatusException(\App\Common\Service\t($exception->getMessage()));
                }
                //推送即时消息 todo
                $socketData = [
                    'type' => 2,
                    'seat' => $params['seat'],
                    'chips' => json_encode($params['chips']),
                ];
                HashNotify::notifyHash($insertData);
                NotifyProxy::notifyBet($roundInfo['table_code'], $roundInfo['round_id'], $socketData);
                WebWsCache::setTableSite($roundInfo['table_code'], $userInfo['id'], $params['seat']);
            } catch (\Throwable $e) {
                \App\Common\Service\logger()->error('注单1-11', [
                    'params' => $params,
                    'code' => $e->getCode(),
                    'msg' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTrace()
                ]);
                \App\Common\Service\console()->info('bet-error-info ---' . json_encode([
                        'error' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]));
                throw new NormalStatusException($e->getMessage());
            } finally {
                $this->lockService->unlock($lockKey);
            }
            return ['amount' => $userInfo['money']];
        } else {
            \App\Common\Service\logger()->error('注单1-12', [
                'msg' => \App\Common\Service\t('common.operation_occurs_too_frequently'),
                'params' => $params
            ]);
            throw new NormalStatusException(\App\Common\Service\t('common.operation_occurs_too_frequently'));
        }
    }


    /**
     * @param $sn
     * @param $uid
     * @param $type
     * @param $amount
     * @param $beforeMoney
     * @param $afterMoney
     * @param $desc
     * @return array
     */
    private static function createLog($sn,$uid,$type,$amount,$beforeMoney,$afterMoney,$desc): array
    {
        return  [
            'uid' => $uid,
            'type' => $type,
            'amount' => $amount,
            'profit' => 0,
            'before_money' => $beforeMoney,
            'after_money' => $afterMoney,
            'original_bet' => 0,
            'currency' => '',
            'currency_rate' => 1,
            'desc' => $desc,
            'game_sn' => $sn,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 验证参数
     * @param array $params
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function validateParams(array $params): void
    {
        if (!in_array($params['seat'], [1, 2, 3, 5, 6, 7])) {
            \App\Common\Service\logger()->error('注单1-验证1', [
                'params' => $params
            ]);
            // 桌台座位号只能是1, 2, 3, 5, 6, 7
            throw new \Exception(\App\Common\Service\t('common.table_seat_error'));
        }
        if (!is_array($params['chips']) || count($params['chips']) == 0) {
            \App\Common\Service\logger()->error('注单1-验证2', [
                'params' => $params
            ]);
            // 投注数据必须是数组且不能为空
            throw new \Exception(\App\Common\Service\t('common.table_chips_error'));
        }
        $chipsArr = [];
        try {
            $userInfo = UserCache::getUserInfo($params['user_id'], ['chips_data']);
            $chipsData = json_decode($userInfo['chips_data'], true)
                ? json_decode($userInfo['chips_data'], true)
                : [];
            if (count($chipsData) > 0) {
                foreach ($chipsData as $item) {
                    if ($item['active'] == 1) {
                        $chipsArr[] = $item['v'];
                    }
                }
            }
        } catch (\Exception $e) {
            \App\Common\Service\logger()->error('查询用户筹码列表失败', [
                'user_id' => $params['user_id'],
                'code' => $e->getCode(),
                'msg' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTrace()
            ]);
        }
        foreach ($params['chips'] as $key => $item) {
            if (!ctype_digit((string)$key) || $key <= 0 || !is_array($item) || count($item) == 0) {
                // $key必须是正整数、$item必须是数组、$item不能为空
                \App\Common\Service\logger()->error('注单1-验证3', [
                    'params' => $params
                ]);
                // 投注数据格式不正确
                throw new \Exception(\App\Common\Service\t('common.table_chips_error'));
            }
            foreach ($item as $k => $v) {
                if (!ctype_digit((string)$k) || $k <= 0 || !ctype_digit((string)$v) || $v <= 0 || $v > 99999) {
                    \App\Common\Service\logger()->error('注单1-验证4', [
                        'params' => $params
                    ]);
                    // 投注数据格式不正确
                    throw new \Exception(\App\Common\Service\t('common.table_chips_error'));
                }
                if (count($chipsArr) > 0 && !in_array($k, $chipsArr)) {
                    // 投注数据格式不正确
                    throw new \Exception(\App\Common\Service\t('common.table_chips_error'));
                }
            }
        }
    }

    /**
     * @param $params
     * @return array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function getGameBet($params): array
    {

        return \App\Common\Service\container()->get(BetService::class)->getUserSite($params['round_id'], $params['table_code']);
    }

    /**
     * @param $params
     * @return int[]
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function cancelBet($params)
    {
        //验证是否达到撤销的限制时间
        $gameInfo = GameResult::where('round_id', $params['round_id'])->first()->toArray();
        if (empty($gameInfo)) {
            throw new NormalStatusException(\App\Common\Service\t('common.round_id_wrong'));
        }
        $tableInfo = Table::where('code', $gameInfo['table_code'])->first();
        $freeTime = $tableInfo['betting_time'] - (time() - $gameInfo['opening_time']);
        if ($freeTime < 5) {
            throw new NormalStatusException(\App\Common\Service\t('common.cannot_cancel_order'));
        }
        //查询这一句总共投了的数据
        $betInfo = UserBet::where('user_id', $params['user_id'])->where('round_id', $params['round_id'])->where('bet_status', 0)->get()->toArray();
        if (empty($betInfo)) {
            throw new NormalStatusException(\App\Common\Service\t('common.cannot_order_cancel'));
        }
        $ids = [];
        $amount = 0;
        foreach ($betInfo as $value) {
            //放入需要更新的id
            $ids[] = $value['id'];
            $amount += $value['bet'];
            $sn = $value['sn'];
        }
        $userInfo = User::find($params['user_id']);
        Db::beginTransaction();
        try {
            $result = UserBet::whereIn('id', $ids)->update(['bet_status' => 3]);
            //增加账变
            \App\Common\Service\container()->get(UserMoneyLogMapper::class)->addLog($userInfo['id'], 4, $amount, $userInfo['money'], $userInfo['money'] + $amount, '取消投注', $sn);
            $userInfo->money += $amount;
            $userInfo->save();
            Db::commit();
        } catch (\Exception $exception) {
            Db::rollBack();
            throw new \Exception($exception->getMessage());
        }
        return ['amount' => $userInfo['money']];
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function getBetTotal($roundId, $table): array
    {
        $tableInfo = TableCache::tableInfo($table, ['id', 'class_id', 'support_super']);
        $totalCollection = $this->mapper->getModel()::query()
            ->where('round_id', $roundId)
            ->where('table_id', $tableInfo['id'])
            ->groupBy('bet_code')
            ->select([
                Db::raw('sum(bet) as totalMoney'),
                Db::raw('count(distinct user_id) as  totalPeople'),
                'bet_code',
            ])->get();

        if (empty($totalCollection)) {
            $returnData['list'] = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA;
            $returnData['betMoney'] = HandlerConf::DEFAULT_BET_MONEY;
            $returnData['count_people'] = HandlerConf::DEFAULT_BET_MONEY;
        } else {
            $handleData = $this->handlerData($totalCollection->toArray(), $tableInfo['support_super']);
            $returnData['list'] = $handleData['list'];
            $returnData['betMoney'] = $handleData['betMoney'];
            $countPeople = $this->mapper->getModel()::query()
                ->where('round_id', $roundId)
                ->where('table_id', $tableInfo['id'])
                ->select([
                        Db::raw('count(distinct user_id) as  totalPeople')
                    ]
                )->get();
            [$countData] = $countPeople->toArray();
            $returnData['count_people'] = $countData['totalPeople'];
        }
        if ($tableInfo['support_super'] == 0) unset($returnData['list']['banker_only_super_six']);
        return $returnData;
    }

    public function handlerData($data, $isSuperSix): array
    {
        $returnData = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA;
        $betMoney = strval(HandlerConf::DEFAULT_BET_MONEY);
        $winBanker = HandlerConf::ALL_BANKER_WIN;
        //不支持banker_only_super_six 那么直接删除
        if ($isSuperSix == 0) unset($winBanker['banker_only_super_six']);
        foreach ($data as $value) {
            if (in_array($value['bet_code'], $winBanker)) {
                $returnData['banker_winner']['bet_amount'] = bcadd($value['totalMoney'],
                    strval($returnData['banker_winner']['bet_amount']), 4);
                $returnData['banker_winner']['total_people'] += $value['totalPeople'];
                $betMoney = bcadd($value['totalMoney'], $betMoney, 4);
            } else {
                $returnData[$value['bet_code']]['bet_amount'] = bcadd($value['totalMoney'],
                    strval($returnData['banker_winner']['bet_amount']), 4);
                $returnData[$value['bet_code']]['total_people'] += $value['totalPeople'];
                $betMoney = bcadd($value['totalMoney'], $betMoney, 4);
            }
        }
        return ['list' => $returnData, 'betMoney' => $betMoney];
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function newBetTotal($roundId, $table): array
    {
        $tableInfo = TableCache::tableInfo($table, ['id', 'class_id', 'support_super']);
        $data = $this->mapper->getModel()::query()
            ->where('round_id', $roundId)
            ->where('table_id', $tableInfo['id'])
            ->where('bet_status', HandlerConf::BET_NO)
            ->groupBy('game_play')->select([
                Db::raw('sum(bet) as totalMoney'),
                Db::raw('count(distinct user_id) as  totalPeople'),
                Db::raw('GROUP_CONCAT(DISTINCT user_id) as peopleList'),
                'game_play',
            ])->get();
        if ($data->isEmpty()) {
            $returnData['list'] = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA_NEW;
            $returnData['betMoney'] = HandlerConf::DEFAULT_BET_MONEY;
            $returnData['count_people'] = HandlerConf::DEFAULT_BET_MONEY;
        } else {
            $handleData = $this->handlerDataNew($data->toArray());
            $returnData['list'] = $handleData['list'];
            $returnData['betMoney'] = $handleData['betMoney'];
            $returnData['count_people'] = $handleData['totalPeople'];
        }
        $returnData = $this->getRobotRound($roundId, $table, $returnData);
        return $returnData;
    }


    public function getRobotRound($roundId, $tableCode, $data): array
    {
        return $data;
        $robotData = RobotBet::where('table_code', $tableCode)
            ->where('round_id', $roundId)
            ->groupBy(['game_play'])
            ->select([
                Db::raw('sum(bet) as totalMoney'),
                Db::raw('count(distinct user_nick) as  totalPeople'),
                Db::raw('GROUP_CONCAT(DISTINCT user_nick) as peopleList'),
                'game_play',
            ])->get();
        if ($robotData->isEmpty()) {
            return $data;
        }
        $robotData = $robotData->toArray();
        $returnData = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA_RELATION;
        $returnMap = $data['list'];
        $totalMoney = $data['betMoney'];
        $totalPeople = $data['count_people'];
        $robotPeople = [];
        foreach ($robotData as $item) {
            $returnMap[$returnData[$item['game_play']]]['bet_amount'] = bcadd(strval($returnMap[$returnData[$item['game_play']]]['bet_amount']), strval($item['totalMoney']), 2);
            $returnMap[$returnData[$item['game_play']]]['total_people'] = $returnMap[$returnData[$item['game_play']]]['total_people'] + $item['totalPeople'];
            $totalMoney = bcadd($item['totalMoney'], strval($totalMoney), 2);
            $explodeData = explode(',', $item['peopleList']);
            foreach ($explodeData as $v) {
                $robotPeople[$v] = $v;
            }
        }
        $data['list'] = $returnMap;
        $data['betMoney'] = $totalMoney;
        $data['count_people'] = count($robotPeople) + $totalPeople;
        return $data;
    }


    public function handlerDataNew($data): array
    {
        $returnData = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA_RELATION;
        $returnMap = HandlerConf::BACCARAT_NUMBER_PLAYER_DATA_NEW;
        $totalMoney = HandlerConf::DEFAULT_BET_MONEY;
        $totalPeople = [];
        foreach ($data as $value) {
            $returnMap[$returnData[$value['game_play']]]['bet_amount'] = bcadd(strval($returnMap[$returnData[$value['game_play']]]['bet_amount']), strval($value['totalMoney']), 2);
            $returnMap[$returnData[$value['game_play']]]['total_people'] = $value['totalPeople'];
            $totalMoney = bcadd($value['totalMoney'], strval($totalMoney), 2);
            $explodeData = explode(',', $value['peopleList']);
            foreach ($explodeData as $v) {
                $totalPeople[$v] = $v;
            }
        }
        return ['list' => $returnMap, 'betMoney' => $totalMoney, 'totalPeople' => count($totalPeople)];
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function getSearchBet($table, $betCode, $number): array
    {
        return $this->mapper->getSearchBet($table, $betCode, $number);
    }

    public function getUserSite($roundId, $table): array
    {
        $tableInfo = TableCache::tableInfo($table, ['id', 'class_id', 'support_super']);
        $data = $this->mapper->getModel()::query()
            ->where('round_id', $roundId)
            ->where('table_id', $tableInfo['id'])
            ->where('bet_status', HandlerConf::BET_NO)
            ->select([
                'seat',
                'chips',
                'bet',
                'game_play',
                'user_id'
            ])->get();
        if ($data->isEmpty()) {
            return $this->getRobotSite($roundId, $table, ['normal' => [], 'sideBet' => []]);
        }
        $data = $data->toArray();
        $userCollection = array_unique(array_column($data, 'user_id'));
        $userCollection = User::whereIn('id', $userCollection)->select(['user_nick', 'account', 'id'])->get()->toArray();
        $userNickCollection = array_column($userCollection, 'user_nick', 'id');
        $userAccountCollection = array_column($userCollection, 'account', 'id');
        $returnData = $side = [];
        foreach ($data as $key => $value) {
            $play = $value['game_play'];
            if ($value['seat'] === HandlerConf::DEFAULT_SIDEKICK) {
                if (isset($side[$play])) {
                    $side[$play] += $value['bet'];
                } else {
                    $side[$play] = floatval($value['bet']);
                }
            } else {
                $chips = Json::decode($value['chips']);
                foreach ($chips as $amount => $number) {
                    if (isset($returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount])) {
                        $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] += $number;
                    } else {
                        $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] = $number;
                    }
                }
                $returnData[$value['user_id']][$play]['user_nick'] = $userNickCollection[$value['user_id']] ?? $userAccountCollection[$value['user_id']];
                $returnData[$value['user_id']][$play]['unique'] = md5(strval($value['user_id']));
            }
        }
        return $this->getRobotSite($roundId, $table, ['normal' => array_values($returnData), 'sideBet' => $side]);
    }


    public function getRobotSite($roundId, $table, $returnData): array
    {
        return $returnData;
        $robotBetData = RobotBet::where('round_id', $roundId)
            ->where('table_code', $table)
            ->select(['game_play', 'bet', 'user_nick'])
            ->get();
        if ($robotBetData->isEmpty()) return $returnData;
        $sideBet = $returnData['sideBet'];
        foreach ($robotBetData->toArray() as $item) {
            if (isset($sideBet[$item['game_play']])) {
                $sideBet[$item['game_play']] += $item['bet'];
            } else {
                $sideBet[$item['game_play']] = floatval($item['bet']);
            }
        }
        $returnData['sideBet'] = $sideBet;
        return $returnData;
    }

    /**
     * @param $uid
     * @param $tableCode
     * @param $number
     * @return array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function searchUserWinner($uid, $tableCode, $number): array
    {

        return $this->mapper->searchUserWinner($uid, $number, $tableCode);
    }

    /**
     * @param $roundId
     * @return array|void
     */
    public function markBetInfo($roundId)
    {
        try {
            //查询当前局号下所有的投注
            $betInfo = UserBet::where($roundId)->get()->toArray();
            if (empty($betInfo)) {
                return;
            }
            //按照用户组装数据
            $userInfo = $lastUserInfo = [];
            foreach ($betInfo as $value) {
                $userInfo[$value['user_id']][] = $value;
            }
            foreach ($userInfo as $userId => $item) {
                //检查个人对刷  只有同时下注了庄和闲的 才检查
                $gamePlayId = array_column($item, 'game_play');
                if (in_array(1, $gamePlayId) && in_array(2, $gamePlayId)) {
                    $zhuangAmount = $xianAmount = 0;
                    foreach ($item as $val) {
                        switch ($val['game_play']) {
                            case 1:
                                $zhuangAmount += $val['bet'];
                                break;
                            case 2:
                                $xianAmount += $val['bet'];
                                break;
                        }
                    }
                    if ($zhuangAmount == $xianAmount) {
                        //金额一样 标记对刷
                        UserBet::where('user_id', $userId)->where($roundId)->whereIn('game_play', [1, 2])->update(['is_brush' => 1]);
                    }
                }
            }
            //所有投注用户的id
            $playUserIds = array_unique(array_column($betInfo, 'user_id'));
            //获取本局下注用户上一局下注的信息
            $str1 = substr($roundId['round_id'], 0, strlen($roundId['round_id']) - 2);
            $str2 = substr($roundId['round_id'], strlen($roundId['round_id']) - 2);
            $lastRoundId = $str1 . ($str2 - 1);
            $lastGameInfo = UserBet::whereIn('user_id', $playUserIds)->where('round_id', $lastRoundId)->get()->toArray();
            if (empty($lastGameInfo)) {
                return;
            }
            foreach ($lastGameInfo as $value) {
                $lastUserInfo[$value['user_id']][] = $value;
            }
            $currentBetInfo = $this->getDealData($userInfo);
            $lastBetInfo = $this->getDealData($lastUserInfo);
            //处理是否是倍投
            foreach ($currentBetInfo as $currentUserId => $value) {
                foreach ($lastBetInfo as $lastUserId => $val) {
                    if ($currentUserId == $lastUserId) {
                        $currentInfo = array_column($value, 'bet', 'game_play');
                        $lastInfo = array_column($val, 'bet', 'game_play');
                        foreach ($currentInfo as $k => $item) {
                            if (isset($lastInfo[$k])) {
                                if ($item / $lastInfo[$k] == 2) {
                                    UserBet::where('user_id', $currentUserId)->where($roundId)->where('game_play', $k)->update(['is_double' => 1]);
                                }
                            }
                        }
                    }
                }
            }
            //验证是否有相同IP的对刷
            $data = UserBet::where($roundId)
                ->select('ip', 'round_id',
                    Db::raw('SUM(CASE WHEN game_play = 1 THEN bet ELSE 0 END) AS bet_sum_game_play_1'),
                    Db::raw('SUM(CASE WHEN game_play = 2 THEN bet ELSE 0 END) AS bet_sum_game_play_2')
                )->groupBy(['ip'])->havingRaw('bet_sum_game_play_1 = bet_sum_game_play_2')->get()->toArray();
            if (!empty($data)) {
                foreach ($data as $value) {
                    UserBet::where($roundId)->where('ip', $value['ip'])->whereIn('game_play', [1, 2])->update(['is_brush' => 1]);
                }
            }
        } catch (\Exception $exception) {
            \App\Common\Service\console()->info('标记投注信息失败 ---' . json_encode(['roundId' => $roundId, 'message' => $exception->getMessage()]));
            throw new \Exception($exception->getMessage());
        }
        return [];
    }

    /**
     * @param $data
     * @return array
     */
    private function getDealData($data)
    {
        $resultArray = [];
        foreach ($data as $key => $value) {
            foreach ($value as $item) {
                // 判断结果数组中是否已经存在相同的键值
                if (isset($resultArray[$key][$item["game_play"]])) {
                    // 如果存在，累加bet值
                    $resultArray[$key][$item["game_play"]]["bet"] += floatval($item["bet"]);
                } else {
                    // 如果不存在，创建新的键值对
                    $resultArray[$key][$item["game_play"]] = [
                        "game_play" => $item["game_play"],
                        "bet" => floatval($item["bet"])
                    ];
                }
            }
        }
        return $resultArray;
    }

    /**
     * @param $data
     * @param $rules
     * @return bool
     */
    private function getPlayAmountDealData($data, $rules, $type): bool
    {
        $result = [];
        foreach ($data as $value) {
            $result[$value['game_play']][] = $value;
        }
        foreach ($result as $key => $value) {
            $amount = 0;
            foreach ($value as $item) {
                $amount += $item['bet'];
            }
            if ($type == 'table') {
                // 当前玩家即将下注金额
                $lastValue = end($value);
                // 当前已下注金额
                $currentAmount = $amount - $lastValue['bet'];
                // 当前最多可下注金额
                $currentBetAvailable = $rules[$key]['max'] - $currentAmount;
                // 如果【当前玩家即将下注金额】大于【桌台最大限红】时
                if ($lastValue['bet'] > $rules[$key]['max']) {
                    throw new \Exception(\App\Common\Service\t('common.bet_amount_many_' . $key . '_' . $type) . $rules[$key]['max']);
                }
                // 如果【当前玩家即将下注金额】大于【当前最多可下注金额】时
                if ($lastValue['bet'] > $currentBetAvailable) {
                    throw new \Exception(\App\Common\Service\t('common.bet_available_amount_many_' . $key) . $currentBetAvailable);
                }
            }
            if ($rules[$key]['min'] > $amount) {
                throw new \Exception(\App\Common\Service\t('common.bet_amount_few_' . $key . '_' . $type) . $rules[$key]['min']);
            }
            if ($rules[$key]['max'] < $amount) {
                throw new \Exception(\App\Common\Service\t('common.bet_amount_many_' . $key . '_' . $type) . $rules[$key]['max']);
            }
        }
        return true;
    }


    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws RedisException
     */
    public function judgeOtherTableBet($tableCode, $uid): bool
    {
        return $this->mapper->getUserSite($tableCode, $uid);
    }

    /**
     * @param $params
     * @param bool $isClient
     * @return array
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function betList($params, bool $isClient=false): array
    {
        \App\Common\Service\console()->info("admin-bet-list" . 'time' . date('Y-m-d H:i:s') . 'data' . json_encode($params));
        if(!$isClient){
            \App\Common\Service\redis()->set('monit',"admin-bet-list-" .  date('Y-m-d H:i:s') . 'data:' . json_encode($params),5);
        }
        $todayStartTime = Time::getStartOfDay(Time::formatTimestamp());
        if (isset($params['created_at']) && !empty($params['created_at'])) {
            $params['begin_time'] = strtotime($params['created_at'][0]);
            $params['end_time'] = strtotime("{$params['created_at'][1]} 23:59:59");
        }
        $field = ['kk_user_bet.*'];
        $params['agent_ids'] = [];
        if (isset($params['admin_id']) && $params['admin_id'] != 1000) {
            // 获取当前所有的下级agentId
            $params['agent_ids'] = \App\Common\Service\container()->get(AgentMapper::class)->getAgentIdsByAdminId($params['admin_id']);
        }
        $result = $this->mapper->getBetList($params, $field);
        $result['pageInfo']['total_profit'] = $result['pageInfo']['total_bet'] = $result['pageInfo']['total_win'] = 0;
        if (!empty($result['items'])) {
            $siteInfo = SiteInfo::get()->toArray();
            $siteNameInfo = array_column($siteInfo, 'site_name', 'site_logo');
            $winRules = [
                1 => '闲赢',
                2 => '和局',
                3 => '庄赢',
                6 => 'super6',
            ];
            $roundIdArr = array_unique(array_column($result['items'], 'round_id'));
            $gameResultTimeArr = GameResult::query()
                ->select(['round_id', 'start_time', 'end_time', 'opening_time'])
                ->whereIn('round_id', $roundIdArr)
                ->get()
                ->keyBy('round_id')
                ->toArray();
            if (!empty($gameResultTimeArr)) {
                foreach ($gameResultTimeArr as $roundId => $item) {
                    $gameResultArr[$roundId] = [
                        'open_betting_at' => date('Y-m-d H:i:s', (int) $item['start_time']),
                        'close_betting_at' => date('Y-m-d H:i:s', (int) $item['opening_time']),
                        'end_at' => date('Y-m-d H:i:s', (int) $item['end_time']),
                    ];
                }
            }
            foreach ($result['items'] as &$value) {
                $value = (array)$value;
                $value['banker'] = $value['player'] = $value['game_result'] = '';   //防止投注了未开奖
                if (!empty($value['original_data'])) {
                    [$banker, $player] = GameResultMapper::getGetPokerInfo(json_decode($value['original_data'], true));
                    $value['banker'] = $banker;
                    $value['player'] = $player;
                    $originalData = json_decode($value['original_data'], true);
                    $value['game_result'] = $winRules[$originalData['winner_mark']] ?? '';
                }
                $value['created_at'] = date('Y-m-d H:i:s', intval($value['created_at']));
                //只有正常下注结算的订单才计算
                if (in_array($value['bet_status'], [0, 1, 2])) {
                    $result['pageInfo']['total_profit'] += $value['profit'];
                    $result['pageInfo']['total_bet'] += $value['bet'];
                    $result['pageInfo']['total_win'] += $value['win'];
                }
                $value['site_logo'] = $siteNameInfo[$value['site_logo']] ?? '';
                $value['open_betting_at'] = $gameResultArr[$value['round_id']]['open_betting_at'] ?? '';
                $value['close_betting_at'] = $gameResultArr[$value['round_id']]['close_betting_at'] ?? '';
                // bet_status 0未派彩
                if ($value['bet_status'] != 0) {
                    $value['end_at'] = $gameResultArr[$value['round_id']]['end_at'] ?? '';
                } else {
                    $value['end_at'] = '';
                }
            }
        }
        //获取用户总的统计信息
        $result['userCount']['total_profit'] = $result['userCount']['total_bet'] = $result['userCount']['total_win'] = 0;
        if (isset($params['user_id']) && $params['user_id'] !== null) {
            $userDataSql = UserBet::whereIn('user_id', $params['user_id'])
                ->when((!empty($params['begin_time']) && !empty($params['end_time'])), function ($query) use ($params) {
                    $query->whereBetween('created_at', [$params['begin_time'], $params['end_time']]);
                });
            if (isset($params['round_id']) && !empty($params['round_id'])) {
                $userDataSql = $userDataSql->where('round_id', $params['round_id']);
            }
            $userDataTotal = $userDataSql->get()->toArray();
            if (!empty($userDataTotal)) {
                foreach ($userDataTotal as $item) {
                    if (in_array($item['bet_status'], [0, 1, 2, 4])) {
                        $result['userCount']['total_profit'] += $item['profit'];
                        $result['userCount']['total_bet'] += $item['bet'];
                        $result['userCount']['total_win'] += $item['win'];
                    }
                }
            }
        }
        //会员盈利统计查询
        $countData = Db::table('kk_user_bet_count_day as d')
            ->where('d.date', '!=', Time::todayRange('Y-m-d')['start_time'])//不包含今日的
            ->when(isset($params['created_at']) && !empty($params['created_at']), function ($query) use ($params) {
                $query->where('d.date', '>=', $params['created_at'][0])
                    ->where('d.date', '<=', $params['created_at'][1]);
            })
            ->when(isset($params['account']) && !empty($params['account']), function ($query) use ($params) {
                $query->leftJoin('kk_user as u', 'd.user_id', '=', 'u.id')
                    ->where('u.account', $params['account']);
            })
            ->when(!empty($params['site_logo']), function ($query) use ($params) {
                $siteId = SiteInfo::query()
                    ->select(['id'])
                    ->where('site_logo', $params['site_logo'])
                    ->value('id');
                $query->where('d.site_id', $siteId);
            });
        if (isset($params['admin_id']) && $params['admin_id'] != 1000) {
            $countData->whereIn('d.agent_id', $params['agent_ids']);
        }

        $countData = $countData->get([
            Db::raw('sum(d.bet) as bet'),
            Db::raw('sum(d.win) as win'),
            Db::raw('sum(d.profit) as profit'),
            Db::raw('sum(d.refund_bet) as refund_bet'),
        ])->toArray();
        //如果时间包含今天 投注表查询实时数据
        if (!isset($params['end_time']) || $params['end_time'] > $todayStartTime) {
            $totalCount = $this->mapper->getModel()->newQuery()
                ->where('created_at', '>=', $todayStartTime)
                ->whereIn('bet_status', [1, 2, 4])
                ->when(isset($params['account']) && !empty($params['account']), function ($query) use ($params) {
                    $query->where('account', $params['account']);
                });
            if (isset($params['admin_id']) && $params['admin_id'] != 1000) {
                $totalCount->whereIn('kk_user_bet.agent_id', $params['agent_ids']);
            }
            if (!empty($params['site_logo'])) {
                $totalCount->where('kk_user_bet.site_logo', $params['site_logo']);
            }
            $totalCount = $totalCount->get([
                Db::raw('sum(if(bet_status IN (1,2),bet,0)) as today_bet'),
                Db::raw('sum(if(bet_status IN (1,2),bet+profit,0)) as today_win'),
                Db::raw('sum(if(bet_status IN (1,2),profit,0)) as today_profit'),
                Db::raw('sum(if(bet_status = 4,bet,0)) as today_refund_bet'),
            ])->toArray();
            if ($countData && $totalCount) {
                $countData[0]->bet += $totalCount[0]['today_bet'];
                $countData[0]->win += $totalCount[0]['today_win'];
                $countData[0]->profit += $totalCount[0]['today_profit'];
                $countData[0]->refund_bet += $totalCount[0]['today_refund_bet'];
            }
        }
        !$isClient && $result['countData'] = $countData[0];
        if($isClient){
           foreach ($result['items'] as $numKey=>$item){
               $result['items'][$numKey]=Helper::unsetField($item,HandlerConf::BET_LIST_UNSET_FIELD);
           }
        }
        return $result;
    }

    public function dayCount($params)
    {
        $agent_id = 0;
        if (isset($params['admin_id']) && $params['admin_id'] != 1000) {
            //根据当前的admin账号 寻找账号下的代理 所包含的用户
            $agent_id = \App\Common\Service\container()->get(AgentMapper::class)->getAgentIdsByAdminId($params['admin_id']);
        }
        if ($params['admin_id'] != 1000 && empty($agent_id)) {
            // 不是超管，并且管理员未绑定代理
            return [
                'items' => [],
                'pageInfo' => [
                    'total' => 0,
                    'currentPage' => 1,
                    'totalPage' => 1
                ],
                'countData' => [
                    'today_bet' => '0.00',
                    'today_win' => '0.00',
                    'today_profit' => '0.00',
                    'today_refund_bet' => '0.00',
                    'all_bet' => '0.00',
                    'all_win' => '0.00',
                    'all_profit' => '0.00',
                    'all_refund_bet' => '0.00',
                    'total_money' => '0.00',
                    'total_add_money' => '0.00',
                    'total_desc_money' => '0.00'
                ]
            ];
        }
        //列表数据，默认今日
        if (!isset($params['created_at']) || empty($params['created_at'])) {
            $params['created_at'] = Time::todayRange();
        } else {
            $params['created_at'] = [
                0 => $params['created_at'][0] . ' 00:00:00',
                1 => $params['created_at'][1] . ' 23:59:59',
            ];
        }
        $query = Db::table('kk_user_bet_count_day as d')
            ->leftJoin('kk_user as u', 'd.user_id', '=', 'u.id')
            ->when($agent_id, function ($query) use ($agent_id) {
                $query->whereIn('u.agent_id', $agent_id);
            });
        $paginate = $query->when(isset($params['account']) && !empty($params['account']), function ($query) use ($params) {
            $query->where('u.account', $params['account']);
        })->when(isset($params['site_logo']) && !empty($params['site_logo']), function ($query) use ($params) {
            $query->where('u.site_logo', $params['site_logo']);
        })
            ->whereBetween('d.date', $params['created_at'])
            ->orderBy('d.date', 'desc')
            ->orderBy('d.bet', 'desc')
            ->paginate(
                (int)($params['pageSize'] ?? 10),
                ['d.*', 'u.id as uid', 'u.account', 'u.site_logo'],
                'page',
                (int)($params['page'] ?? 1)
            );
        $data = \App\Common\Service\container()->get(UserBetCountDayMapper::class)->setPaginate($paginate);
        foreach ($data['items'] as &$item) {
            $item->created_at = $item->date;
        }
        //根据时间赛选数数据
        $params['created_at'] = [
            0 => strtotime(array_values($params['created_at'])[0]),
            1 => strtotime(array_values($params['created_at'])[1]),
        ];
        $todayStartTime = strtotime(date('Y-m-d'));
        $todayEndTime = strtotime(date('Y-m-d 23:59:59'));
        $todayData = Db::table('kk_user_bet as b')
            ->leftJoin('kk_user as u', 'b.user_id', '=', 'u.id')
            ->when($agent_id, function ($query) use ($agent_id) {
                $query->whereIn('b.agent_id', $agent_id);
            })
            ->whereIn('b.bet_status', [1, 2, 4])
            ->whereBetween('b.created_at', [
                $todayStartTime,
                $todayEndTime
            ])
//            ->where('b.created_at', '>=', Time::getStartOfDay(Time::formatTimestamp()))
            ->first([
                Db::raw('sum(if(b.bet_status IN (1,2),bet,0)) as today_bet'),
                Db::raw('sum(if(b.bet_status IN (1,2),bet+profit,0)) as today_win'),
                Db::raw('sum(if(b.bet_status IN (1,2),profit,0)) as today_profit'),
                Db::raw('sum(if(b.bet_status = 4,bet,0)) as today_refund_bet'),
            ]);

        //历史统计数据
        $aalData = Db::table('kk_user_bet_count_day as d')
            ->leftJoin('kk_user as u', 'd.user_id', '=', 'u.id')
            ->where('d.date', '!=', Time::todayRange('Y-m-d')['start_time'])//不包含今日的
            ->when($agent_id, function ($query) use ($agent_id) {
                $query->whereIn('u.agent_id', $agent_id);
            })->first([
                Db::raw('sum(d.bet) as all_bet'),
                Db::raw('sum(d.win) as all_win'),
                Db::raw('sum(d.profit) as all_profit'),
                Db::raw('sum(d.refund_bet) as all_refund_bet'),
            ]);
        $userMoney = \App\Common\Service\container()->get(\App\Common\Service\UserService::class)->userMoneyCount($agent_id);
        $data['countData'] = array_merge((array)$todayData, (array)$aalData, $userMoney);
        return $data;
    }

    /**
     * @param $params
     * @return array|array[]
     */
    public function getUserBetInfoByRoundId($params)
    {
        $data = $this->mapper->getModel()::query()
            ->where('round_id', $params['round_id'])
            ->where('user_id', $params['user_id'])
            ->where('bet_status', HandlerConf::BET_NO)
            ->select([
                'seat',
                'chips',
                'bet',
                'game_play',
                'user_id'
            ])->get();
        if ($data->isEmpty()) {
            return ['normal' => [], 'sideBet' => []];
        }
        $data = $data->toArray();
        $userCollection = array_unique(array_column($data, 'user_id'));
        $userCollection = User::whereIn('id', $userCollection)->select(['user_nick', 'account', 'id'])->get()->toArray();
        $userNickCollection = array_column($userCollection, 'user_nick', 'id');
        $userAccountCollection = array_column($userCollection, 'account', 'id');
        $returnData = $side = [];
        foreach ($data as $key => $value) {
            $play = $value['game_play'];
            if ($value['seat'] === HandlerConf::DEFAULT_SIDEKICK) {
                if (isset($side[$play])) {
                    $side[$play] += $value['bet'];
                } else {
                    $side[$play] = floatval($value['bet']);
                }
            } else {
                $chips = Json::decode($value['chips']);
                foreach ($chips as $amount => $number) {
                    if (isset($returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount])) {
                        $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] += $number;
                    } else {
                        $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] = $number;
                    }
                }
                $returnData[$value['user_id']][$play]['user_nick'] = $userNickCollection[$value['user_id']] ?? $userAccountCollection[$value['user_id']];
                $returnData[$value['user_id']][$play]['unique'] = md5(strval($value['user_id']));
            }
        }
        return ['normal' => array_values($returnData), 'sideBet' => $side];
    }

    /**
     * @param $params
     * @return void
     * @throws \Exception
     */
    public function exportBetInfo($params)
    {
        \App\Common\Service\console()->info('export-info-' . json_encode($params));
        if (empty($params['created_at'])) {
            throw new \Exception(\App\Common\Service\t('common.select_time'));
        }
        if (isset($params['created_at']) && !empty($params['created_at'])) {
            $params['begin_time'] = strtotime($params['created_at'][0]);
            $params['end_time'] = strtotime("{$params['created_at'][1]} 23:59:59");
            if ($params['end_time'] - $params['begin_time'] > 35 * 86400) {
                throw new \Exception(sprintf(t('common.export_max_days'), 35));
            }
        }
        $result = $this->mapper->getBetTotalList($params);
        $exportData = [
            [
                '下注编号',
                '用户账号',
                '桌号',
                '局号',
                '玩法',
                '投注金额',
                '盈亏金额',
                '开牌数据',
                '游戏结果',
                '状态',
                '站点信息',
                '投注时间',
                '开盘时间',
                '封盘时间',
                '结束时间',
                '是否免佣',
                'IP',
                '是否对刷',
                '是否倍投',
                '靴数',
                '局数'
            ],
        ];
        if (empty($result)) {
            throw new \Exception(\App\Common\Service\t('common.no_betting_info'));
        }
        $winRules = [
            1 => '闲赢',
            2 => '和局',
            3 => '庄赢',
            6 => 'super6',
        ];
        $betStatus = [
            0 => '未派彩',
            1 => '自动派彩',
            2 => '手动派彩',
            3 => '取消投注',
            4 => '和局已退款',
            5 => '后台退款'
        ];
        $yesOrNo = [
            0 => '否',
            1 => '是'
        ];
        foreach ($result as $value) {
            $value = get_object_vars($value);
            $originalData = json_decode($value['original_data'], true);
            $data = [
                $value['sn'],
                $value['account'],
                substr($value['round_id'], 0, 4),
                $value['round_id'],
                HandlerConf::TG_TABLE_RULES_CLASSIFY_INFO[$value['game_play']],
                $value['bet'],
                $value['profit'],
                '庄（' . $originalData['banker_pointer'] . '） 闲（' . $originalData['player_pointer'] . ')',
                $winRules[$originalData['winner_mark']],
                $betStatus[$value['bet_status']],
                $value['site_logo'],
                date('Y-m-d H:i:s', intval($value['created_at'])),
                date('Y-m-d H:i:s', (int) $value['open_betting_at']),
                date('Y-m-d H:i:s', (int) $value['close_betting_at']),
                ($value['bet_status'] != 0) ? date('Y-m-d H:i:s', (int) $value['end_at']) : '',
                $yesOrNo[$value['is_commission_free']],
                $value['ip'],
                $yesOrNo[$value['is_brush']],
                $yesOrNo[$value['is_double']],
                $value['shore_count'],
                $value['game_number'],
            ];
            array_push($exportData, $data);
        }
        \App\Common\Service\console()->info('export-info-data');
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($exportData as $rowIndex => $rowData) {
            foreach ($rowData as $colIndex => $cellData) {
                $sheet->setCellValueByColumnAndRow($colIndex + 1, $rowIndex + 1, $cellData);
            }
        }
        $writer = new Xlsx($spreadsheet);
        $time = (int) (microtime(true) * 1000);
        $code = substr(str_shuffle('0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ'), 0, 6);
        $xlsxName = "{$time}{$code}";
        $filePath = \App\Common\Service\BASE_PATH . '/public/betInfo' . $xlsxName . '.xlsx';
        \App\Common\Service\console()->info('export-address-' . $filePath);
        $writer->save($filePath);
        $url = 'betInfo' . $xlsxName . '.xlsx';
        \App\Common\Service\console()->info('export-address-url-' . $filePath);
        return ['url' => $url];
//        $path = 'public/excel/betInfo.xlsx';
//        $s3 = container()->get(FilesystemFactory::class)->get('s3');
//        $s3->writeStream($path, fopen($filePath, 'r'));
    }

    /**
     * @param $params
     * @return array
     */
    public function getRoundBetInfo($params)
    {
        $data = Db::table('kk_user_bet')->leftJoin('kk_user', 'kk_user_bet.user_id', '=', 'kk_user.id')
            ->where('kk_user_bet.round_id', $params['round_id'])
            ->select(['kk_user_bet.bet', 'kk_user_bet.win', 'kk_user_bet.account', 'kk_user.user_nick'])->get()->toArray();
        $result = $userData = [];
        $total = 0;
        if (!empty($data)) {
            foreach ($data as $value) {
                $value = get_object_vars($value);
                $userData[$value['account']][] = $value;
            }
            foreach ($userData as $account => $item) {
                $win = $bet = 0;
                foreach ($item as $value) {
                    $userNick = $value['user_nick'];
                    $win += $value['win'];
                    $bet += $value['bet'];
                    $total += $value['win'];
                }
                $result['data'][] = [
                    'user_nick' => $userNick,
                    'account' => $account,
                    'bet' => $bet,
                    'win' => $win,
                ];
            }
            $result['total_win'] = $total;
        }
        return $result;
    }

    /**
     * @param array $params
     * @return array|array[]
     */
    public function getUserBetInfoByRoundIdList(array $params): array
    {
        $result['list'] = [];
        foreach ($params['round_id'] as $roundId) {
            $result['list'][$roundId] = [
                'round_id' => $roundId,
                'normal' => [],
                'sideBet' => []
            ];
        }
        $userBetList = $this->mapper->getModel()::query()
            ->select([
                'round_id',
                'seat',
                'chips',
                'bet',
                'game_play',
                'user_id'
            ])
            ->whereIn('round_id', $params['round_id'])
            ->where([
                'user_id' => $params['user_id'],
                'bet_status' => HandlerConf::BET_NO
            ])
            ->get()
            ->toArray();
        if (count($userBetList) == 0) {
            $result['list'] = array_values($result['list']);
            return $result;
        }
        $userBetUniqueList = [];
        foreach ($userBetList as $item) {
            $userBetUniqueList[$item['round_id']][] = $item;
        }
        foreach ($userBetUniqueList as $roundId => $data) {
            $userCollection = array_unique(array_column($data, 'user_id'));
            $userCollection = User::query()
                ->select(['user_nick', 'account', 'id'])
                ->whereIn('id', $userCollection)
                ->get()
                ->toArray();
            $userNickCollection = array_column($userCollection, 'user_nick', 'id');
            $userAccountCollection = array_column($userCollection, 'account', 'id');
            $returnData = $side = [];
            foreach ($data as $value) {
                $play = $value['game_play'];
                if ($value['seat'] === HandlerConf::DEFAULT_SIDEKICK) {
                    if (isset($side[$play])) {
                        $side[$play] += $value['bet'];
                    } else {
                        $side[$play] = floatval($value['bet']);
                    }
                } else {
                    $chips = Json::decode($value['chips']);
                    foreach ($chips as $amount => $number) {
                        if (isset($returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount])) {
                            $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] += $number;
                        } else {
                            $returnData[$value['user_id']][$play]['seat'][$value['seat']][$amount] = $number;
                        }
                    }
                    $returnData[$value['user_id']][$play]['user_nick'] = $userNickCollection[$value['user_id']] ?? $userAccountCollection[$value['user_id']];
                    $returnData[$value['user_id']][$play]['unique'] = md5(strval($value['user_id']));
                }
            }
            $result['list'][$roundId] = [
                'round_id' => $roundId,
                'normal' => array_values($returnData),
                'sideBet' => $side
            ];
        }
        $result['list'] = array_values($result['list']);
        return $result;
    }

}
