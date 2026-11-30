# 注册登录与手机号作用分析

> 分析范围：`yudao-module-member`（用户 App 端认证）、`yudao-module-system`（管理后台认证 + 短信验证码服务）。
> 结论来源：源码 `yudao-module-member-biz` / `yudao-module-system-biz`，路径均相对仓库根目录。
> 生成日期：2026-11-20。

## 1. 总体结论

项目有两套相互独立的认证体系，**手机号在两套体系中的地位完全不同**：

| 维度 | 用户 App 端（member 模块） | 管理后台（system 模块） |
| --- | --- | --- |
| 登录入口 | `AppAuthController` → `/app-api/member/auth/*` | `AuthController` → `/admin-api/system/auth/*` |
| 用户表 | `member_user`（`MemberUserDO`） | `system_users`（`AdminUserDO`） |
| 手机号地位 | **核心身份凭证**：`member_user.mobile` 有 `uk_mobile` 唯一索引，是"注册即登录"的主键式标识 | **辅助字段**：`AdminUserDO.mobile` 普通字段，仅用于后台短信登录找人 |
| 登录方式 | 手机+密码、短信验证码、微信小程序手机号一键登录、友盟一键登录、碑帖 token 同步登录、社交登录 | 用户名+密码（含图形验证码）、短信验证码、社交快捷登录 |
| 手机号未注册时 | **自动注册并登录**（`createUserIfAbsent`） | **拒绝登录**（`USER_NOT_EXISTS` / `AUTH_MOBILE_NOT_EXISTS`） |
| Token 体系 | `OAuth2TokenApi`（system 模块提供，userType=MEMBER） | 同一 OAuth2 体系（userType=ADMIN） |

## 2. 手机号在会员端的作用（重点）

### 2.1 账号唯一标识（注册即登录）

- `MemberUserDO.mobile`（`dal/dataobject/user/MemberUserDO.java:47`）带 `uk_mobile` 唯一索引；用户名概念在会员端不存在，**手机号就是账号**。
- 所有"拿得到手机号"的登录方式最终都收敛到 `MemberUserService.createUserIfAbsent(mobile, registerIp, terminal, registerChannel)`
  （`service/user/MemberUserServiceImpl.java:143`）：
  1. `selectByMobile` 命中 → 直接返回已有用户（登录）；
  2. 未命中 → `createUser` 注册新用户：随机 UUID 初始密码、昵称"用户+6位随机数"、`levelId=1`（有手机号才算正式会员等级）、按 `registerChannel`（bt/miniProgram/lptAPP/btAPP）打用户标签，事务提交后发 MQ 用户创建消息。
- 即：**会员端没有独立的"注册"接口，注册是登录的副作用**。

### 2.2 各登录方式获取手机号的途径

| 登录方式 | 手机号来源 | 关键代码 |
| --- | --- | --- |
| 手机+密码登录 | 用户直接输入，`getUserByMobile` 找人后校验密码 | `MemberAuthServiceImpl.login0` |
| 短信验证码登录 | 用户输入手机号 + 短信验证码（场景 `MEMBER_LOGIN`） | `MemberAuthServiceImpl.smsLogin` |
| 微信小程序手机号一键登录 | 前端 `wx.getPhoneNumber` 的 `phoneCode` → `socialClientApi.getWxMaPhoneNumberInfo` 解析运营商手机号 | `MemberAuthServiceImpl.weixinMiniAppLogin` |
| 友盟一键登录 | 友盟 SDK token → `UmengVerifyService.getMobileByToken` 调阿里云取号接口换手机号 | `MemberAuthServiceImpl.umengLogin`、`service/umeng/UmengVerifyServiceImpl` |
| 碑帖用户同步登录 | 碑帖系统 token → `TabletLoginService.parseLoginToken` 调外部接口解析出 `phone` | `MemberAuthServiceImpl.tabletLogin`、`service/tablet/TabletLoginServiceImpl` |
| 社交登录（微信小程序 code） | **不涉及手机号**：按 openid/unionid 已绑定关系找人；未绑定时 `createUser2` 注册**无手机号**用户，后续再通过换绑/一键登录补手机号 | `MemberAuthServiceImpl.socialLogin`、`MemberUserServiceImpl.createUser2` |

### 2.3 手机号的验证码场景（SmsSceneEnum）

`yudao-module-system-api` 的 `SmsSceneEnum`：

| 场景 | 编号 | 模板编码 | 手机号来源与前置校验 |
| --- | --- | --- | --- |
| MEMBER_LOGIN 会员登录 | 1 | user-sms-login | 用户输入；不校验是否注册（登录时自动注册） |
| MEMBER_UPDATE_MOBILE 修改手机 | 2 | user-update-mobile | 新手机号需未被他人占用（`AUTH_MOBILE_USED`） |
| MEMBER_UPDATE_PASSWORD 修改密码 | 3 | user-update-password | 无需前端传，服务端取当前登录用户手机号 |
| MEMBER_RESET_PASSWORD 忘记密码 | 4 | user-reset-password | 手机号必须已注册（`USER_MOBILE_NOT_EXISTS`） |
| MEMBER_DELETE_USER 注销账号 | 5 | user-delete | 传入手机号必须属于当前登录用户 |
| ADMIN_MEMBER_LOGIN 后台登录 | 21 | admin-sms-login | 手机号必须已存在后台账号 |

前置校验位于 `MemberAuthServiceImpl.sendSmsCode`（member 端）与 `AdminAuthServiceImpl.sendSmsCode`（admin 端）。

### 2.4 手机号换绑与账号合并

换绑入口有三个，最终都走 `MemberUserServiceImpl.assignMobile`（`MemberUserServiceImpl.java:432`）：

| 入口 | 触发枚举 | 说明 |
| --- | --- | --- |
| `PUT /app-api/member/user/update-mobile`（旧+新双验证码，旧验证码可空） | UPDATE_MOBILE_SMS | 用户自助换绑 |
| `PUT /app-api/member/user/update-mobile-by-weixin`（微信 phoneCode） | UPDATE_MOBILE_WEIXIN | 小程序授权手机号换绑 |
| `MemberUserApi.updateUserMobile`（跨模块 API，如礼金模块绑定） | UPDATE_MOBILE_API | 服务端代绑 |

`assignMobile` 的核心规则：
1. 新旧手机号相同 → 幂等返回；
2. 新手机号无人使用 → 直接更新 `member_user.mobile`，且首次绑定手机号时补 `levelId=1`；
3. 新手机号已被**其它账号**占用：
   - 当前用户已有手机号 → 抛 `USER_MOBILE_USED`（换绑冲突拒绝）；
   - 当前用户**无手机号**（如微信小程序注册的无手机号账号）→ 触发 `memberUserMergeService.mergeAccount` **账号合并**（把旧手机号账号合并进当前账号，记录 `member_user_merge_log`）。
- 手机号统一 `normalizeMobile` 归一化：去空白、去 `+86`/`86` 前缀。

### 2.5 手机号的其它用途

- **找回密码**：`resetUserPassword` 以手机号定位用户 + `MEMBER_RESET_PASSWORD` 验证码。
- **修改密码**：`updateUserPassword` 用当前用户手机号 + `MEMBER_UPDATE_PASSWORD` 验证码。
- **注销账号**：`deleteUser` 需 `MEMBER_DELETE_USER` 验证码（`AppMemberUserController#deleteUser`）。
- **登录日志**：`LoginLogCreateReqDTO.username` 记录的即手机号。
- **跨模块业务凭证**：如 pay 模块礼金发放以手机号找人（`MemberUserApi.getUserByMobile`），详见 `wallet-user-win-prize.md`。
- **格式校验**：`@Mobile` 注解（`yudao-framework/yudao-common/.../validation/Mobile.java`），11 位大陆手机号。

### 2.6 验证码发送与校验机制（system 模块支撑）

`SmsCodeServiceImpl`（system-biz）：
- 发送频控：同一手机号两次发送需间隔 `sendFrequency`；当天发送次数超 `sendMaximumQuantityPerDay` 拒绝。
- 验证码落库 `system_sms_code`（mobile/code/scene/todayIndex/used），有效期 `expireTimes`，**一次性使用**（`used` 标记，`useSmsCode` 校验后置位）。
- `specialMobiles` 配置的特殊手机号固定验证码 `6666`。
- 实际下发走 `SmsSendService.sendSingleSms`（按场景的 templateCode 路由到阿里云/腾讯云短信渠道）。

### 2.7 免验证码后门（需知悉）

`MemberAuthServiceImpl` 中硬编码：
- 手机号 `18945072305` + 验证码 `9999` 可**免发短信直接登录**（`SMS_LOGIN_BYPASS_MOBILE`，注释写明"测试/线上均可用"）。
- 叠加 `SmsCodeProperties.specialMobiles` 的固定验证码 `6666`。
两者均为有意保留的测试通道，属于安全敏感点。

## 3. 接口罗列

### 3.1 用户 App 端认证 `/app-api/member/auth`（`AppAuthController`）

| 接口 | 方法 | 说明 | 手机号作用 |
| --- | --- | --- | --- |
| `/app-api/member/auth/login` | POST | 手机+密码登录 | 账号=手机号；可选携带 social 参数顺带绑定社交账号 |
| `/app-api/member/auth/sms-login` | POST | 手机+验证码登录（未注册自动注册） | 主键式账号；支持 registerChannel/loginFlag |
| `/app-api/member/auth/send-sms-code` | POST | 发送验证码（5 个会员场景，见 2.3） | 按场景做占用/存在性预校验 |
| `/app-api/member/auth/validate-sms-code` | POST | 仅校验验证码（不消耗，validate 场景） | — |
| `/app-api/member/auth/logout` | POST | 登出（移除 accessToken） | — |
| `/app-api/member/auth/refresh-token` | POST | 刷新令牌 | — |
| `/app-api/member/auth/validate-token` | GET | 校验 token 能否解析（过期也算 true） | — |
| `/app-api/member/auth/social-login` | POST | 微信小程序 code 登录（openid/unionid 维度） | 不用手机号；未注册则建无手机号账号 |
| `/app-api/member/auth/weixin-mini-app-login` | POST | 小程序手机号一键登录 | phoneCode 换手机号后自动注册/登录 |
| `/app-api/member/auth/umeng-login` | POST | 友盟一键登录 | 友盟 token 换手机号后自动注册/登录 |
| `/app-api/member/auth/tablet-login` | POST | 碑帖用户同步登录（PermitAll） | 碑帖 token 解析出手机号后自动注册/登录 |
| `/app-api/member/auth/social-auth-redirect` | GET | 社交授权跳转 URL | — |
| `/app-api/member/auth/create-weixin-jsapi-signature` | GET | 微信 JS-SDK 签名 | — |

### 3.2 用户 App 端个人中心 `/app-api/member/user`（`AppMemberUserController`）

| 接口 | 方法 | 说明 | 手机号作用 |
| --- | --- | --- | --- |
| `/app-api/member/user/get` | GET | 获得基本信息（含手机号） | 展示 |
| `/app-api/member/user/update` | PUT | 修改基本信息 | — |
| `/app-api/member/user/update-mobile` | PUT | 修改手机（旧/新双验证码） | 换绑+冲突合并（见 2.4） |
| `/app-api/member/user/update-mobile-by-weixin` | PUT | 微信授权码换绑手机 | 同上 |
| `/app-api/member/user/update-password` | PUT | 修改密码 | 当前手机号验证码校验 |
| `/app-api/member/user/reset-password` | PUT | 忘记密码重置 | 手机号+验证码定位用户 |
| `/app-api/member/user/delete` | DELETE | 注销账号 | 手机号验证码校验 |

### 3.3 管理后台 `/admin-api/system/auth`（`AuthController`）

| 接口 | 方法 | 说明 | 手机号作用 |
| --- | --- | --- | --- |
| `/admin-api/system/auth/login` | POST | 账号密码登录（可配图形验证码） | 不用手机号（username） |
| `/admin-api/system/auth/sms-login` | POST | 短信验证码登录 | `getUserByMobile` 找后台用户，**不自动注册** |
| `/admin-api/system/auth/send-sms-code` | POST | 发送后台登录验证码 | 手机号必须已有后台账号（`AUTH_MOBILE_NOT_EXISTS`） |
| `/admin-api/system/auth/logout` | POST | 登出 | — |
| `/admin-api/system/auth/refresh-token` | POST | 刷新令牌 | — |
| `/admin-api/system/auth/get-permission-info` | GET | 获取登录用户权限/角色/菜单 | — |
| `/admin-api/system/auth/social-login` | POST | 社交快捷登录（须预先绑定） | 不用手机号 |
| `/admin-api/system/auth/social-auth-redirect` | GET | 社交授权跳转 | — |

> 管理后台无独立的"修改手机号"接口，`AdminUserDO.mobile` 随用户管理/个人信息维护接口更新，仅作为短信登录的查找字段。

## 4. 典型流程：短信验证码登录（含注册）

```
客户端                     yudao-server
  │  POST /app-api/member/auth/send-sms-code {mobile, scene=1}
  │───────────────────────────────────────────▶ MemberAuthServiceImpl.sendSmsCode
  │                                            └─▶ SmsCodeApi.sendSmsCode（system 模块）
  │                                                ├─ 频控/当日上限校验，生成 code 落库 system_sms_code
  │                                                └─ SmsSendService 按模板 user-sms-login 下发短信
  │  POST /app-api/member/auth/sms-login {mobile, code, registerChannel?, loginFlag?}
  │──────────────────────────────────────────▶ MemberAuthServiceImpl.smsLogin
  │                                            ├─ smsCodeApi.useSmsCode（校验+标记已用；白名单手机号跳过）
  │                                            ├─ userService.createUserIfAbsent(mobile)   ← 注册即登录
  │                                            ├─ （可选）bindSocialUser 绑定微信
  │                                            ├─ createLoginLog（username=mobile）
  │                                            └─ oauth2TokenApi.createAccessToken → accessToken/refreshToken
  │◀───────────────────────────────────────────  AppAuthLoginRespVO{userId, accessToken, refreshToken, expiresTime, openid?}
```

## 5. 关键源码索引

| 内容 | 路径 |
| --- | --- |
| App 认证控制器 | `yudao-module-member/yudao-module-member-biz/.../controller/app/auth/AppAuthController.java` |
| 会员认证服务 | 同模块 `service/auth/MemberAuthServiceImpl.java` |
| 会员用户服务（注册/换绑/合并） | 同模块 `service/user/MemberUserServiceImpl.java` |
| 友盟取号 | 同模块 `service/umeng/UmengVerifyServiceImpl.java` |
| 碑帖 token 解析 | 同模块 `service/tablet/TabletLoginServiceImpl.java` |
| 跨模块用户 API | `yudao-module-member-api/.../api/user/MemberUserApi.java`（getUserByMobile/updateUserMobile） |
| 后台认证控制器/服务 | `yudao-module-system-biz/.../controller/admin/auth/AuthController.java`、`service/auth/AdminAuthServiceImpl.java` |
| 验证码服务 | `yudao-module-system-biz/.../service/sms/SmsCodeServiceImpl.java` |
| 场景枚举 | `yudao-module-system-api/.../enums/sms/SmsSceneEnum.java` |
| 手机号校验注解 | `yudao-framework/yudao-common/.../validation/Mobile.java` |
