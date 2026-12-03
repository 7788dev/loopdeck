<?php

namespace app\index\controller;

use app\index\model\Accounts;
use app\index\model\Jobs;
use app\index\model\Kms;
use app\index\model\TaskLogs;
use app\index\model\Tasks;
use app\index\model\Users;
use app\service\AutomaticSchedule;
use app\service\NotificationService;
use app\service\NotificationSite;
use app\service\EpicSubscription;
use app\service\BilibiliTaskExecutor;
use app\service\UserNotificationSettings;
use app\service\QrcodeUpload;
use netease\QRcode;
use think\exception\ValidateException;
use think\facade\Request;
use think\facade\Session;
use think\facade\Cache;
use think\facade\Db;
class Ajax extends Common
{
	protected $middleware = ["app\\middleware\\CheckLoginUser", "app\\middleware\\CheckAjaxRequest"];
	public function __construct()
	{
	}
	public function bilibili($act = null)
	{
		// Compatibility entry for deployments that still expose controller auto-routing.
		return (new \app\index\controller\Bilibili())->handle($act);
	}


    public function agentrouter($act = null)
    {
        return (new \app\index\controller\Agentrouter())->handle($act);
    }

    public function anyrouter($act = null)
    {
        return (new \app\index\controller\Anyrouter())->handle($act);
    }
	public function sport($act = null)
	{
		// Compatibility guard for deployments that still allow controller auto-routing.
		return response('Not Found', 404);
	}
    public function heybox($act = null)
    {
        return response('Not Found', 404);
    }

    public function epic($act = null)
    {
        if ($act === 'weeklygames') {
            try {
                $catalog = (new \epic\Epic())->refreshCatalog(
                    (string)Request::param('refresh', '') === '1'
                );
                $games = (array)($catalog['games'] ?? []);
                $error = (string)($catalog['error'] ?? '');
                $fetchedAt = (int)($catalog['fetched_at'] ?? 0);
                return resultJson($games === [] && $error !== '' ? 0 : 1, $error, [
                    'html' => $games === []
                        ? ''
                        : \think\facade\View::fetch('common/epic_games', ['list' => $games]),
                    'count' => count($games),
                    'updated_at' => $fetchedAt,
                    'updated_label' => $fetchedAt > 0 ? date('m-d H:i', $fetchedAt) : '',
                    'stale' => (bool)($catalog['stale'] ?? false),
                    'refreshing' => (bool)($catalog['refreshing'] ?? false),
                    'error' => $error,
                ]);
            } catch (\Throwable $exception) {
                return resultJson(0, '周免信息获取失败，请稍后重试', [
                    'html' => '', 'count' => 0, 'updated_at' => 0, 'updated_label' => '',
                    'stale' => true, 'refreshing' => false, 'error' => '周免信息获取失败，请稍后重试',
                ]);
            }
        }
        return resultJson(0, 'Epic 提醒已移至个人中心，请在那里选择渠道和通知时间', [
            'url' => '/index/console/user/profile#notifications',
        ]);
    }

	public function qrcode($act = null)
	{
		if ($act === "uploads") {
			try {
				$file = Request::file("file");
			} catch (\Throwable $exception) {
				return resultJson(0, in_array($exception->getCode(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
					? '图片不能超过 2MB' : '上传失败，请重新选择图片');
			}
			$type = (string)Request::post("type", "");
			if (!$file instanceof \think\File && (int)Request::server('CONTENT_LENGTH', 0) > QrcodeUpload::MAX_BYTES) {
				return resultJson(0, '图片不能超过 2MB');
			}
			if (!$file instanceof \think\File || !in_array($type, ["alipay", "qq", "wechat"], true)) {
				return resultJson(0, "上传参数错误");
			}
			try {
				$text = QrcodeUpload::decode($file->getPathname());
			} catch (\InvalidArgumentException $exception) {
				return resultJson(0, $exception->getMessage());
			} catch (\Throwable $exception) {
				$text = false;
			}
			if (!is_string($text) || $text === "" || strlen($text) > 2048 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
				return resultJson(0, "未识别到有效二维码内容");
			}
			return resultJson(1, "识别成功", ["type" => $type, "url" => $text]);
		}
		if ($act === "create") {
			$data = Request::post();
			$name = trim((string)($data["name"] ?? ""));
			if ($name === "" || mb_strlen($name) > 40 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
				return resultJson(0, "收款识别码长度应为 1 到 40 个字符");
			}
			foreach (["alipay_url", "qq_url", "wechat_url"] as $field) {
				// These end up in a public redirect and in the console UI, so
				// only absolute http(s) URLs are accepted.
				$value = payment_qrcode_url(str_replace('_url', '', $field), (string)($data[$field] ?? ""));
				if ($value === "" || preg_match('/[\x00-\x1F]/', $value)) {
					return resultJson(0, "收款码内容无效，请上传收款二维码（微信支持 wxp 收款码）");
				}
				$data[$field] = $value;
			}
			$data = [
				"name" => $name,
				"alipay_url" => $data["alipay_url"],
				"qq_url" => $data["qq_url"],
				"wechat_url" => $data["wechat_url"],
			];
			$saved = Accounts::addQrcode("qrcode", $name, $data);
			if ((int)($saved->getData()['code'] ?? 0) !== 1) {
				return $saved;
			}
			$payload = get_Domain() . "index/index/qrcode?uid=" . (int)Session::get('user.uid') . '&name=' . rawurlencode($name);
			ob_start();
			(new QRcode())->png($payload, false, QR_ECLEVEL_M, 8, 2);
			$image = base64_encode((string)ob_get_clean());
			return resultJson(1, "生成成功", $image);
		}
		if ($act === "delete") {
			$userId = (string)Request::post("user_id", "");
			return Accounts::delQrcodeByUserId($userId)
				? resultJson(1, "删除成功")
				: resultJson(0, "删除失败");
		}
		return resultJson(0, "未知操作");
	}

	public function user($act = null)
	{
		switch ($act) {
			case "profile":
				$data = [
					'nickname' => trim((string)Request::post('nickname', '')),
					'qq' => trim((string)Request::post('qq', '')),
					'mail' => trim((string)Request::post('mail', '')),
				];
				try {
					validate(\app\index\validate\Users::class)->scene('profile')->check($data);
				} catch (ValidateException $exception) {
					return resultJson(0, $exception->getMessage());
				}
				if (Users::where('mail', $data['mail'])->where('uid', '<>', Session::get('user.uid'))->find()) {
					return resultJson(0, '该邮箱已被其他账号使用，请更换邮箱');
				}
				$current = Users::findByUid(Session::get('user.uid'));
				if ($current && $current['nickname'] === $data['nickname'] && $current['qq'] === $data['qq'] && $current['mail'] === $data['mail']) {
					return resultJson(1, '资料未变化，无需重复保存');
				}
				if (Users::updateByUid(Session::get("user.uid"), $data)) {
					return resultJson(1, "修改成功");
				} else {
					return resultJson(0, "修改失败，无修改");
				}
				break;
			case 'notification':
				try {
					$uid = (int)Session::get('user.uid');
					$webId = (int)Session::get('user.web_id');
					$input = Request::post();
					if (!empty($input['enabled']) && !empty($input['epic_free_games'])
						&& (int)strtotime((string)Session::get('user.vip_end', '')) <= time()) {
						return resultJson(0, 'Epic 周免提醒需要有效会员，其他推送不受影响');
					}
					$settings = new UserNotificationSettings();
					// Lazy schema/migration DDL must precede the save transaction.
					$settings->get($uid, $webId);
					$emailAvailable = (new NotificationSite())->get($webId)['email_available'];
					$data = Db::transaction(static function () use ($settings, $uid, $webId, $input, $emailAvailable): array {
						$public = $settings->save($uid, $webId, $input, $emailAvailable);
						EpicSubscription::sync($uid, $webId, $settings->get($uid, $webId));
						return $public;
					});
					return resultJson(1, '推送设置已保存', $data);
				} catch (\InvalidArgumentException $exception) {
					return resultJson(0, $exception->getMessage());
				} catch (\Throwable $exception) {
					return resultJson(0, '推送设置保存失败，请稍后重试');
				}
			case 'notificationTest':
				$channel = (string)Request::post('channel', 'bark');
				if (!in_array($channel, UserNotificationSettings::CHANNELS, true)) {
					return resultJson(0, '不支持的推送渠道');
				}
				try {
					$key = 'notification_test_' . (int)Session::get('user.web_id') . '_' . (int)Session::get('user.uid') . '_' . $channel;
					if (Cache::get($key)) {
						return resultJson(0, '测试推送每个渠道每分钟最多一次，请稍后重试');
					}
					Cache::set($key, 1, 60);
					$result = (new NotificationService())->sendTest((array)Session::get('user'), $channel);
					return resultJson(!empty($result['success']) ? 1 : 0, (string)$result['message']);
				} catch (\Throwable $exception) {
					return resultJson(0, '测试推送失败，请检查设置后重试');
				}
			case "passWord":
				$_var_48 = Request::post();
				$_var_49 = Users::changePassWord(Session::get("user.uid"), $_var_48);
				return $_var_49;
				break;
		}
	}
	public function shop($act = null)
	{
		switch ($act) {
			case "activate":
				$_var_55 = Request::post();
				return Kms::activate($_var_55);
			default:
				return response("页面不存在", 404);
		}
	}
	public function clearCache()
	{
		// Flushing the opcode cache makes every subsequent request recompile
		// the whole application, so it must stay an administrator action.
		if ((int)Session::get("user.power") !== 6 || (int)Session::get("user.web_id") !== (int)WEB_ID) {
			return resultJson(0, "权限不足");
		}
		if (!function_exists("opcache_reset") || !opcache_reset()) {
			return resultJson(0, "清理缓存失败");
		}
		return resultJson(1, "清理缓存成功");
	}
}
