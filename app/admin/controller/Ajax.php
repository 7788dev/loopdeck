<?php
declare (strict_types=1);

namespace app\admin\controller;

use app\admin\model\Accounts;
use app\admin\model\Jobs;
use app\admin\model\Notice;
use app\admin\model\Tasks;
use app\admin\model\Weblist;
use app\admin\validate\Notices as NoticesValidate;
use app\admin\validate\Tasks as TasksValidate;
use app\admin\validate\Users as UsersValidate;
use app\index\controller\Common;
use app\index\model\Kms;
use app\index\model\Users;
use app\service\BilibiliTaskExecutor;
use app\service\AgentRouterProxySettings;
use app\service\AnyRouterProxySettings;

use app\service\SystemUpdater;
use PHPMailer\PHPMailer\PHPMailer;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Request;
use think\facade\Session;

class Ajax extends Common
{
    protected $middleware = [
        'app\middleware\CheckLoginUser',
        'app\middleware\CheckUserPower',
        'app\middleware\CheckAjaxRequest',
    ];

    public function zipExtract($src, $dest)
    {
        return false;
    }

    public function clearLogs()
    {
        $limit = filter_var(Request::post('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (!Request::isPost() || $limit === false) {
            return resultJson(0, '清理数量必须在 1 到 1000 之间');
        }
        $ids = Db::name('task_logs')->order('id', 'asc')->limit($limit)->column('id');
        $deleted = $ids ? Db::name('task_logs')->whereIn('id', $ids)->delete() : 0;
        return resultJson(1, '已清理 ' . $deleted . ' 条最早的任务日志');
    }

    public function set($act = null)
    {
        switch ($act) {

            case 'anyrouterProxy':
                if (!Request::isPost()) {
                    return response('Method Not Allowed', 405);
                }
                try {
                    $settings = new AnyRouterProxySettings();
                    $settings->save(Request::post());
                    return resultJson(1, 'AnyRouter 平台代理已保存', $settings->present());
                } catch (\InvalidArgumentException $exception) {
                    return resultJson(0, $exception->getMessage());
                } catch (\Throwable $exception) {
                    return resultJson(0, '代理保存失败，请确认任务空闲后重试');
                }
            case 'agentrouterProxy':
                if (!Request::isPost()) {
                    return response('Method Not Allowed', 405);
                }
                try {
                    $settings = new AgentRouterProxySettings();
                    $settings->save(Request::post());
                    return resultJson(1, 'AgentRouter 平台代理已保存', $settings->present());
                } catch (\InvalidArgumentException $exception) {
                    return resultJson(0, $exception->getMessage());
                } catch (\Throwable $exception) {
                    return resultJson(0, '代理保存失败，请确认任务空闲后重试');
                }
            case 'info':
                $data = Request::post();
                if (Weblist::updateByWebid(1, $data)) {
                    // 站点信息（域名/名称等）被 LoadConfigs 缓存，保存后立即失效
                    \app\middleware\LoadConfigs::invalidate();
                    return resultJson(1, '信息修改成功');
                }
                break;
            case 'config':
                $data = Request::post();
                $clearMailValue = $data['clear_mail_pwd'] ?? '0';
                if (!in_array($clearMailValue, [0, 1, '0', '1', false, true], true)) {
                    return resultJson(0, '发信密码清除选项无效');
                }
                $clearMailPassword = in_array($clearMailValue, [1, '1', true], true);
                unset($data['clear_mail_pwd']);
                if ($clearMailPassword) {
                    $data['mail_pwd'] = '';
                }
                $table = Weblist::configTableName(config('database.connections.mysql.prefix', 'cloud_'));
                if ($table === null || empty($data)) {
                    return resultJson(0, '站点配置无效');
                }

                $records = [];
                foreach ($data as $key => $value) {

                    if (is_string($key) && str_starts_with(strtolower($key), AnyRouterProxySettings::PREFIX)) {
                        return resultJson(0, '请通过 AnyRouter 平台代理设置保存');
                    }
                    if (is_string($key) && str_starts_with(strtolower($key), AgentRouterProxySettings::PREFIX)) {
                        return resultJson(0, '请通过 AgentRouter 平台代理设置保存');
                    }
                    if (!is_string($key)
                        || preg_match('/\A[A-Za-z0-9_.-]{1,255}\z/', $key) !== 1
                        || (!is_scalar($value) && $value !== null)
                    ) {
                        return resultJson(0, '配置项格式无效');
                    }
                    $value = (string)$value;
                    if ($key === 'mail_pwd' && $value === '' && !$clearMailPassword) {
                        continue;
                    }
                    if (strlen($value) > 65535) {
                        return resultJson(0, '配置内容过长');
                    }
                    if (in_array($key, ['mail_enabled', 'mail_invalid', 'bark_enabled', 'is_netease_tool'], true)
                        && !in_array($value, ['0', '1'], true)
                    ) {
                        return resultJson(0, '开关配置只能为 0 或 1');
                    }
                    if ($key === 'netease_tool_limit'
                        && (preg_match('/\A[1-9]\d{0,3}\z/', $value) !== 1 || (int)$value > 1000)
                    ) {
                        return resultJson(0, '网易云工具每日次数必须在 1 到 1000 之间');
                    }
                    if ($key === 'interval'
                        && (preg_match('/\A[1-9]\d{0,3}\z/', $value) !== 1 || (int)$value > 500)
                    ) {
                        return resultJson(0, '每次执行任务数量必须在 1 到 500 之间');
                    }
                    if (in_array($key, ['site_template', 'index_template', 'login_template'], true)) {
                        return resultJson(0, '模板选择已移除');
                    }
                    if ($key === 'reg_iplimit') {
                        return resultJson(0, '注册 IP 限制已移除，请刷新页面后保存');
                    }
                    $records[] = [$key, $value];
                }

                try {
                    Db::transaction(static function () use ($table, $records): void {
                        foreach ($records as [$key, $value]) {
                            Db::execute(
                                "INSERT INTO `{$table}` (`k`, `v`) VALUES (:config_key, :config_value) "
                                . "ON DUPLICATE KEY UPDATE `v` = :updated_value",
                                [
                                    'config_key' => $key,
                                    'config_value' => $value,
                                    'updated_value' => $value,
                                ]
                            );
                        }
                    });
                } catch (\Throwable $exception) {
                    return resultJson(0, '配置保存失败');
                }
                // 配置项被 LoadConfigs 缓存 60 秒，保存后立即失效保证即时生效
                \app\middleware\LoadConfigs::invalidate();
                return resultJson(1, '配置保存成功');
                break;
            case 'testSendMail':
                $host = trim((string)Request::post('mail_smtp', ''));
                $port = (int)Request::post('mail_port', 0);
                $username = trim((string)Request::post('mail_name', ''));
                $password = (string)Request::post('mail_pwd', '');
                if ($password === '' && (string)Request::post('clear_mail_pwd', '0') !== '1') {
                    $password = (string)config('sys.mail_pwd', '');
                }
                $recipient = trim((string)Session::get('user.mail', ''));

                $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
                    || preg_match('/\A(?=.{1,253}\z)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\z/', $host) === 1;
                if (!$validHost || $port < 1 || $port > 65535 || !check_mail($username) || $password === '') {
                    return resultJson(0, 'SMTP 配置格式无效');
                }
                if (!check_mail($recipient)) {
                    return resultJson(0, '请先为当前管理员账号设置有效邮箱');
                }

                try {
                    $mail = new PHPMailer(true);
                    $mail->isSMTP();
                    $mail->Host = $host;
                    $mail->SMTPAuth = true;
                    $mail->Username = $username;
                    $mail->Password = $password;
                    $mail->Port = $port;
                    $mail->SMTPSecure = $port === 465
                        ? PHPMailer::ENCRYPTION_SMTPS
                        : PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->CharSet = 'UTF-8';
                    $mail->Timeout = 8;
                    $mail->getSMTPInstance()->Timelimit = 8;
                    $mail->setFrom($username, (string)config('web.webname', 'LoopDeck'));
                    $mail->addAddress($recipient);
                    $mail->isHTML(true);
                    $mail->Subject = (string)config('web.webname', 'LoopDeck') . ' - 测试邮件';
                    $mail->Body = '<p>SMTP 信息推送配置测试成功。</p>';
                    $mail->send();
                    return resultJson(1, '测试邮件发送成功，请检查管理员邮箱');
                } catch (\Throwable $exception) {
                    return resultJson(0, '测试邮件发送失败，请检查 SMTP 配置');
                }
        }
    }

    public function task($act = null)
    {
        switch ($act) {
            case 'add':
                $task = new Tasks();
                $data = Request::post();
                try {
                    validate(TasksValidate::class)->scene('add')->check($data);
                } catch (ValidateException $e) {
                    //验证失败 输出错误信息
                    return resultJson(-1, $e->getMessage());
                }
                if ($task->addTask($data)) {
                    return resultJson(1, '添加成功');
                } else {
                    return resultJson(0, '添加失败');
                }
                break;
            case 'list':
                $task = new Tasks();
                return $task->getAllTask();
                break;
            case 'getInfo':
                $task = new Tasks();
                $data = Request::post();
                return $task->getById($data['id']);
                break;
            case 'set':
                switch ($act) {
                    default:
                        if (WEB_ID != 1) {
                            return resultJson(0, '无权修改任务定义');
                        }
                        $task = new Tasks();
                        $jobs = new Jobs();
                        $data = Request::post();
                        // Raw POST used to be written straight into the row, so
                        // columns the form never exposes (execute_name, type)
                        // were writable by anyone reaching this endpoint.
                        $editable = array_intersect_key($data, array_flip([
                            'name', 'describe', 'icon', 'execute_rate', 'more', 'state', 'vip', 'order',
                        ]));
                        foreach ($editable as $value) {
                            if (!is_scalar($value) && $value !== null) {
                                return resultJson(0, '任务配置格式无效');
                            }
                        }
                        $oTask = $task->where('id', '=', $data['id'])->find();
                        if (!$oTask || $editable === []) {
                            return resultJson(0, '任务不存在或没有可修改的内容');
                        }
                        $offline = (string)$oTask['type'] === 'bilibili'
                            && BilibiliTaskExecutor::offlineReason((string)$oTask['execute_name']) !== null;
                        $up_task = $task->where('id', '=', $data['id'])->update($editable);
                        if ($up_task == 0) {  // 无修改
                            if ($offline) {
                                $jobs->where('type', '=', $oTask['type'])->where('do', '=', $oTask['execute_name'])
                                    ->update(['state' => 0, 'nextExecute' => 0]);
                            }
                            return resultJson(1, '保存成功');
                        } else {
                            $requiresVip = (int)($editable['vip'] ?? $oTask['vip']) === 1;
                            $jobRows = $jobs->where('type', '=', $oTask['type'])
                                ->where('do', '=', $oTask['execute_name'])
                                ->field('id,uid,state')
                                ->select()->toArray();
                            if ($offline) {
                                // Editing copy or prices must not re-enable or reschedule anything:
                                // one bulk statement replaces the per-row loop.
                                $jobs->where('type', '=', $oTask['type'])
                                    ->where('do', '=', $oTask['execute_name'])
                                    ->update(['state' => 0, 'nextExecute' => 0]);
                            } elseif ($requiresVip) {
                                // Expired VIP rows are the only state change this edit can make;
                                // fetch every owner's membership in one query instead of per row.
                                $uids = array_values(array_unique(array_map('intval', array_column($jobRows, 'uid'))));
                                $vipEndByUid = $uids === []
                                    ? []
                                    : Users::whereIn('uid', $uids)->column('vip_end', 'uid');
                                foreach ($jobRows as $value) {
                                    $expired = (int)strtotime((string)($vipEndByUid[$value['uid']] ?? '')) <= time();
                                    if ($expired && (int)$value['state'] !== 0) {
                                        $jobs->where('id', '=', $value['id'])->update(['state' => 0]);
                                    }
                                }
                            }
                            return resultJson(1, '保存成功');
                        }
                        break;
                }
                break;
            case 'delete':
                $task = new Tasks();
                $id = Request::post('id');
                if ($task->where('id', '=', $id)->delete()) {
                    return resultJson(1, '删除任务成功');
                } else {
                    return resultJson(0, '删除任务失败');
                }
                break;
        }
    }

    public function data($act = null, $do = null)
    {
        switch ($act) {
            case 'list':
                switch ($do) {
                    case 'users':
                        return Users::getUserList();
                        break;
                    case 'kms':
                        return Kms::getKmList();
                        break;
                    case 'notices':
                        return Notice::getNoticeList();
                        break;
                    case 'accounts':
                        return Accounts::getAccountList();
                        break;
                }
                break;
            case 'add':
                switch ($do) {
                    case 'km':
                        return Kms::admin_add(Request::post());
                    case 'notice':
                        $data = Request::post();
                        //自动验证
                        try {
                            validate(NoticesValidate::class)->scene('add')->check($data);
                        } catch (ValidateException $e) {
                            //验证失败 输出错误信息
                            return resultJson(-1, $e->getMessage());
                        }
                        return Notice::add($data);
                        break;
                }
                break;
            case 'delete':
                switch ($do) {
                    case 'user':
                        $id = Request::post('id');
                        if ($id == 1) {
                            return resultJson(0, '不能删除管理员');
                        }
                        if (Users::adminDelByUid($id)) {
                            return resultJson(1, '删除成功');
                        } else {
                            return resultJson(0, '删除失败或无权操作该用户');
                        }
                        break;
                    case 'km':
                        $id = Request::post('id');
                        if (Kms::delByid($id)) {
                            return resultJson(1, '删除成功');
                        } else {
                            return resultJson(0, '删除失败');
                        }
                        break;
                    case 'usedkm':
                        if (Kms::AdminDelUse()) {
                            return resultJson(1, '清空已使用卡密成功');
                        } else {
                            return resultJson(0, '没有可清空的卡密');
                        }
                        break;
                    case 'notice':
                        $id = Request::post('id');
                        if (Notice::delByid($id)) {
                            return resultJson(1, '删除成功');
                        } else {
                            return resultJson(0, '删除失败');
                        }
                        break;
                    case 'account':
                        $id = Request::post('id');
                        return Accounts::delByid($id)
                            ? resultJson(1, '删除成功')
                            : resultJson(0, '账号不存在或删除失败');
                        break;
                }
                break;
            case 'set':
                switch ($do) {
                    case 'user':
                        $data = Request::post();
                        $up = [];
                        if (!empty($data['password'])) {
                            try {
                                validate(UsersValidate::class)->scene('edit')->check($data);
                            } catch (ValidateException $e) {
                                //验证失败 输出错误信息
                                return resultJson(-1, $e->getMessage());
                            }
                           $up['password'] = password_hash((string)$data['password'], PASSWORD_DEFAULT);
                           $up['sid'] = null;
                        }
                        foreach (['vip_start' => 'vip_start', 'vip_end' => 'vip_end'] as $field) {
                            $value = trim((string)($data[$field] ?? ''));
                            if ($value !== '' && !strtotime($value)) {
                                return resultJson(0, '会员时间格式无效');
                            }
                            $up[$field] = $value === '' ? null : $value;
                        }
                        if ((string)($data['vip_permanent'] ?? '') === '1') {
                            $up['vip_end'] = \app\service\RedemptionPlan::PERMANENT_VIP_END;
                            $up['vip_start'] = $up['vip_start'] ?? date('Y-m-d');
                        }
                        foreach (['quota' => 100000, 'state' => 1] as $field => $max) {
                            if ($field === 'quota' && (string)($data['quota_unlimited'] ?? '') === '1') {
                                $up[$field] = \app\service\RedemptionPlan::UNLIMITED_ACCOUNTS;
                                continue;
                            }
                            $value = trim((string)($data[$field] ?? '0'));
                            if ($value !== '' && (!ctype_digit($value) || (int)$value > $max)) {
                                return resultJson(0, '用户属性取值超出允许范围');
                            }
                            $up[$field] = (int)$value;
                        }
                        $qq = trim((string)($data['qq'] ?? ''));
                        if ($qq !== '' && (!ctype_digit($qq) || strlen($qq) > 15)) {
                            return resultJson(0, 'QQ号格式无效');
                        }
                        $up['qq'] = $qq;
                        $mail = trim((string)($data['mail'] ?? ''));
                        if ($mail !== '' && !check_mail($mail)) {
                            return resultJson(0, '邮箱格式无效');
                        }
                        $up['mail'] = $mail;
                        if (Users::adminUpdateByUid($data['id'] ?? 0, $up)) {
                            return resultJson(1, '编辑用户成功');
                        } else {
                            return resultJson(0, '编辑失败，无修改或无权操作该用户');
                        }
                        break;
                    case 'notice':
                        $id = Request::post('id');
                        $data = Request::post();
                        if (Notice::updateByid($id, $data)) {
                            return resultJson(1, '修改成功');
                        }
                        break;
                }
                break;
            case 'info':
                switch ($do) {
                    case 'user':
                        $data = Request::post();
                        return Users::adminFindByUid($data['id'] ?? 0)
                            ?: resultJson(0, '用户不存在或无权查看');
                    case 'notice':
                        $notices = new Notice();
                        $data = Request::post();
                        $record = $notices->findById($data['id']);
                        if ($record) {
                            // The admin detail modal renders `content` as HTML
                            // (app.min.js get_url). The user dashboard filters
                            // the same stored value through safe_html, so the
                            // admin view must not bypass that sanitizer.
                            $record['content'] = safe_html((string)$record['content']);
                        }
                        return $record;
                }
                break;
        }
        return response('未知操作', 404);
    }

    /**
     * The page may only read the updater state or queue an earlier check;
     * the updater container keeps every Docker operation to itself.
     */
    public function updater($act = null)
    {
        if (WEB_ID != 1) {
            return resultJson(0, '非法请求');
        }
        $updater = new SystemUpdater();
        switch ($act) {
            case 'status':
                return resultJson(1, '', array_intersect_key($updater->status(), array_flip([
                    'current_version',
                    'latest_version',
                    'status',
                    'message',
                    'checked_at',
                    'check_requested_at',
                    'check_request_stale',
                    'manual_check_available', 'manual_check_hint', 'error', 'check_started_at',
                    'phase', 'phase_started_at', 'updated_at', 'finished_at', 'cooldown_seconds',
                    'elapsed_seconds', 'heartbeat_age_seconds', 'probe_completed', 'probe_total',
                    'mirror_attempt', 'mirror_total', 'next_check_at', 'version_source', 'image_repository',
                ])));
            case 'check':
                if (!Request::isPost()) {
                    return resultJson(0, '请求方式无效');
                }
                $result = $updater->requestCheck();
                return resultJson($result['accepted'] ? 1 : 0, $result['message']);
        }
        return response('未知操作', 404);
    }

}
