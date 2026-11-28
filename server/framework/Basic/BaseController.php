<?php

declare(strict_types=1);

/**
 * This file is part of FssPhp Framework.
 *
 * @link     https://github.com/xuey490/novaphp
 * @license  https://github.com/xuey490/novaphp/blob/main/LICENSE
 *
 * @Filename: BaseController.php
 * @Date: 2025-12-10
 * @Developer: xuey863toy
 * @Email: xuey863toy@gmail.com
 */

namespace Framework\Basic;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Framework\Core\App;
use Framework\Basic\Traits\CrudActionTrait;
use Framework\Basic\Traits\CrudFilterTrait;
use Framework\Basic\Traits\CrudFormatterTrait;
use Framework\Basic\Traits\CrudQueryTrait;
use Framework\Database\DatabaseFactory;
use Framework\DI\Injectable;
use Symfony\Component\HttpFoundation\Request;


abstract class BaseController
{
    use CrudActionTrait;
    use CrudFilterTrait;
    use CrudFormatterTrait;
    use CrudQueryTrait;

    // 引入注入能力
    use Injectable;

    protected Request $request;

    protected DatabaseFactory $db;

    protected object $service;

    // 子类只需要定义这个属性
    protected string $serviceClass = '';
	
	protected string $daoClass = ''; // 新增	
	
	protected string $validatorClass ='';

    protected ?object $validator = null;

	protected ContainerInterface $container;

    // 构造函数不接受参数，完全由内部解决
    public function __construct()
    {
        $this->inject();
		
		$this->container = app();
		
        // 1. 获取全局 Request - 优先从 ContextBag 获取，再从容器获取
        $this->request = \Framework\DI\ContextBag::get('request') ?? app('request');

        // 2. 获取全局 DB
        $this->db = app('db');

        // 3. 【自动初始化 Service】
        // 只有子类定义了 serviceClass 父类自动帮你实例化，没定义就算了，说明这个控制器不需要通用CRUD
        // 场景1：定义了具体的业务 Service (如 ProductService)
        if (!empty($this->serviceClass)) {
            $this->service = App()->make($this->serviceClass);
        } 
        // 场景2：只定义了 DAO，没有定义 Service -> 使用通用 Service 包装 DAO
        elseif (!empty($this->daoClass)) {
            // 实例化通用服务
            $genericService = App()->make(\Framework\Basic\GenericService::class);
            
            // 实例化 DAO
            $dao = App()->make($this->daoClass);
            
            // 手动注入 DAO 到通用服务中 (需要在 BaseService 提供一个 setDao 方法或者通过反射/属性赋值)
            // 假设 BaseService 继承的 Injectable 或本身有 setDao
            if (method_exists($genericService, 'setDao')) {
                $genericService->setDao($dao);
            } else {
                 // 简单粗暴的属性注入（如果是 protected 需要想办法，或者把 BaseService::$dao 改为 public/setter）
                 // 或者利用框架的容器去绑定
            }
            
            $this->service = $genericService;
        }
		
        if (!empty($this->validatorClass)) {
            $this->validator = App()->make($this->validatorClass);
        } 
		
        // 4. 钩子
        $this->initialize();
    }

    /**
     * 子类可根据需要覆盖 lifecycle.
     */
    protected function initialize(): void
    {
    }

    /**
     * 返回成功 JSON.
     */
    protected function success(mixed $data = [], string $msg = 'success', int $code = 200): BaseJsonResponse
    {
        return BaseJsonResponse::success($data, $msg, $code);
    }

    /**
     * 返回失败 JSON.
     */
    protected function fail(string $msg = 'error', int $code = 1): BaseJsonResponse
    {
        return BaseJsonResponse::fail($msg, [], $code);
    }

    /**
     * 服务端错误.
     */
    protected function error(string $msg = 'server error'): BaseJsonResponse
    {
        return BaseJsonResponse::error($msg, 500);
    }

    /**
     * 统一的异常 → 失败响应转换（信息脱敏）
     *
     * 本项目惯例：服务层用 \Exception/\RuntimeException 抛业务校验消息
     * （如"用户名已存在"），这类消息对客户端可读，透传保留用户体验；
     * 而 PDO/数据库查询/类型错误等内部异常消息会泄漏表结构、SQL、路径，
     * 必须脱敏为通用提示并落日志。
     *
     * @param \Throwable $e 捕获的异常
     * @param int $code 响应 code（业务失败一般 400/403）
     * @return BaseJsonResponse
     */
    protected function failFromException(\Throwable $e, int $code = 400): BaseJsonResponse
    {
        // PDOException（含其子类 QueryException，数据库相关异常全部命中）
        // 与 Error（含 TypeError 等引擎错误）属于内部异常，消息必须脱敏；
        // 其余按项目惯例视为业务校验异常，消息原样透传
        $isInternal = $e instanceof \PDOException
            || $e instanceof \Error;

        if (!$isInternal) {
            // 业务校验类消息：按原样返回
            return $this->fail($e->getMessage(), $code);
        }

        // 内部异常：日志落详情，响应脱敏
        try {
            app('log')->error('[Controller] 内部异常已脱敏', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        } catch (\Throwable $logError) {
            // 日志通道异常时降级到 error_log
            error_log('[Controller] ' . get_class($e) . ': ' . $e->getMessage());
        }

        return $this->fail('系统繁忙，请稍后再试', 500);
    }

    /**
     * 获取当前请求对象
     * 优先使用方法参数传入的 $request，其次使用构造函数中的全局 $request
     *
     * @param Request|null $request
     * @return Request
     */
    protected function getCurrentRequest(?Request $request = null): Request
    {
        return $request ?? $this->request;
    }

    /**
     * 获取并缓存 JSON Body
     *
     * 缓存挂在 Request attributes 上（随请求对象销毁），避免常驻进程下
     * static 缓存因 spl_object_id 复用导致跨请求数据串扰与内存泄漏。
     * JSON 请求优先返回 XssFilterMiddleware 写入 request bag 的过滤后数据，
     * 防止原始 body 绕过 XSS 过滤层。
     *
     * @param Request|null $request 请求对象（可选）
     * @return array<mixed> */
    protected function getJsonBody(?Request $request = null): array
    {
        $req = $this->getCurrentRequest($request);

        if ($req->attributes->has('_json_body_cache')) {
            /** @var mixed $cached */
            $cached = $req->attributes->get('_json_body_cache');

            return is_array($cached) ? $cached : [];
        }

        $contentType = (string) $req->headers->get('CONTENT_TYPE');
        $decoded = [];

        $content = $req->getContent();
        if ($content !== '') {
            $tmp = json_decode($content, true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        }

        if (str_contains(strtolower($contentType), 'application/json') && $req->request->count() > 0) {
            /** @var array<mixed> $filtered */
            $filtered = $req->request->all();
            $decoded = $filtered;
        }

        $req->attributes->set('_json_body_cache', $decoded);

        return $decoded;
    }

    /**
     * 获取请求参数，并支持可选的 XSS 过滤.
     *
     * 支持从以下来源获取参数：
     * 1. Query 参数 (GET)
     * 2. Request 参数 (POST 表单)
     * 3. JSON Body (PUT/POST JSON 请求)
     *
     * @param string $key     参数名
     * @param mixed  $default 默认值
     * @param bool   $filter  是否开启 XSS 过滤（默认开启）
     * @param Request|null $request 请求对象（可选）
     */
    protected function input(string $key, mixed $default = null, bool $filter = true, ?Request $request = null): mixed
    {
        $req = $this->getCurrentRequest($request);

        // 1. 优先从 Query (GET) 获取
        $value = $req->query->get($key);

        // 2. 从 Request (POST 表单) 获取
        if ($value === null) {
            $value = $req->request->get($key);
        }

        // 3. 从 JSON Body 获取（支持 PUT/POST JSON 请求）
        if ($value === null) {
            $jsonBody = $this->getJsonBody($req);
            if (isset($jsonBody[$key])) {
                $value = $jsonBody[$key];
            }
        }

        // 4. 如果所有来源都没有，使用默认值
        if ($value === null) {
            return $default;
        }

        // 5. 如果开启过滤，且值是字符串，则进行转义
        if ($filter && is_string($value)) {
            $value = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }

        return $value;
    }

    /**
     * 获取所有请求参数（合并 GET、POST、JSON Body）
     *
     * @param Request|null $request 请求对象（可选）
     * @return array<mixed> */
    protected function inputAll(?Request $request = null): array
    {
        $req = $this->getCurrentRequest($request);
        return array_merge(
            $req->query->all(),
            $req->request->all(),
            $this->getJsonBody($req)
        );
    }


}
