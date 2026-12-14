# geo-cms 授权桥接说明

## 与「兜客AI 授权码后台」的关系

- **零侵入**：授权服务器（www.vdouk.cn/license/）的代码与数据库**完全不动**。
  本模块只是 HTTP 调用 `verify.php` 的 activate / check 接口。
- CMS 站点在授权服务器看来就是一台普通设备（device_id 形如 `cms-xxxx`），
  激活记录、设备数限制、文章额度、图片额度全部复用现有表，
  在授权后台（admin.php）可正常查看 / 禁用 / 解绑。
- 后台「概览」页会显示授权状态与套餐额度。

## 登录方式

| 方式 | 适用 |
|---|---|
| 管理员口令（config.php 的 CMS_ADMIN_PASS） | 站长本人，永远可用 |
| 激活码登录（DK- 开头） | 启用桥接时出现；验证通过即获得后台会话 |

## 打包客户独立版（剥离授权功能）

三选一即可，CMS 其余功能零影响：

1. `config.php` 中 `CMS_LICENSE_ENABLE` 改为 `false`；
2. 直接删除 `license_bridge.php`（admin.php 已做存在性守护）；
3. 部署脚本里排除该文件。

同时建议把 `CMS_DEV_API_KEY`、`CMS_ADMIN_PASS` 换成客户自己的值。

## 相关配置（config.php）

```php
define('CMS_LICENSE_ENABLE', true);      // 总开关
define('CMS_LICENSE_VERIFY_URL', 'https://www.vdouk.cn/license/verify.php');
define('CMS_LICENSE_CACHE_HOURS', 24);   // 校验结果本地缓存时长，期间不重复请求
```

缓存落在系统临时目录（geo-cms-lic-*.json），不动 CMS 数据库结构。
