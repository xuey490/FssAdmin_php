<?php

/**
 * 应用级全局辅助函数
 *
 * 注意：禁止在此定义 getCurrentUser()/getCurrentTenantId() 之类的
 * 身份/租户全局桩函数。此类信息必须通过 Request 上下文获取：
 * - 当前用户ID：Framework\Tenant\TenantContext::getUserId()
 * - 当前租户ID：Framework\Tenant\TenantContext::getTenantId()
 * - 当前用户对象：$request->attributes->get('current_user')
 *
 * 历史遗留的硬编码桩（固定返回用户1/租户2）已移除，
 * 该桩曾被 framework/Basic/BaseTpORMModel.php 的 function_exists()
 * 回退逻辑命中，会导致 ThinkORM 驱动下租户隔离与操作人记录失效。
 */
