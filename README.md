# PHP 简易分流跳转器

这是一个单文件 PHP 分流工具，适合放在宝塔/aaPanel 新建的 PHP 站点里使用。

访问网站根路径时，程序会读取访客 IP、设备、系统、浏览器、User-Agent、来源、URL 参数、请求头等信息，然后按后台配置判断：

```text
流量进入
  -> 符合过滤条件
      -> 跳转到“符合条件 URL”
  -> 不符合过滤条件
      -> 跳转到“不符合条件 URL”
```

## 文件

- `index.php`：主程序，放到网站根目录。
- `data/config.json`：后台保存的配置，首次运行自动生成。
- `logs/access-YYYY-MM-DD.log`：访问日志，按天生成。

## 安装

1. 在宝塔中新建一个 PHP 网站。
2. 把 `index.php` 上传到网站根目录。
3. 修改 `index.php` 顶部后台密码：

```php
$ADMIN_PASSWORD = 'change-this-password';
```

4. 访问后台：

```text
https://你的域名/admin
```

如果 `/admin` 打不开或 404，在宝塔站点伪静态里加入：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

## 后台配置

后台主要有三块：

- `符合条件跳转到`：过滤条件命中时跳转的 URL。
- `不符合条件跳转到`：过滤条件未命中时跳转的 URL。
- `过滤条件`：你要检测的 IP、设备、请求头等规则。

匹配方式有两种：

- `全部已填写条件都满足才算符合`
- `任意一个已填写条件满足就算符合`

如果你只想按 IP 段判断，建议只填写 `IP / IP 段`，其他条件留空。

## 支持的过滤条件

### IP / IP 段

一行一个，支持单个 IP 和 CIDR：

```text
1.2.3.4
8.8.8.0/24
2001:db8::/32
```

### 设备类型

```text
desktop
mobile
tablet
```

### 系统

```text
ios
android
windows
macos
linux
```

### 浏览器

```text
chrome
safari
firefox
edge
opera
wechat
```

### User-Agent 包含

按关键词匹配 User-Agent：

```text
MicroMessenger
Android
iPhone
```

### 来源 Referer 包含

```text
google.
facebook.
example.com
```

### 访问路径包含

```text
/go
/landing
```

### URL 参数

格式是 `名称=值`，一行一个：

```text
channel=ads
source=google
```

访问：

```text
https://你的域名/?channel=ads
```

即可命中 `channel=ads`。

### 请求头 Header

格式是 `名称=值`，一行一个：

```text
cf-ipcountry=US
x-source=abc
```

## CIDR 不命中排查

如果你填写了 IP 段但没有命中，优先看后台底部“最近日志”：

- `匹配 IP`：程序实际拿来判断的 IP。
- `REMOTE_ADDR`：PHP 直接看到的来源 IP。
- `XFF`：`X-Forwarded-For` 请求头。
- `CF IP`：Cloudflare 的 `CF-Connecting-IP`。

常见原因：

1. 其他条件没有清空。  
   例如 IP 段命中了，但设备条件还填了 `mobile`，电脑访问会被判定为不符合。

2. 使用了 CDN 或反向代理。  
   PHP 看到的可能是代理 IP，不是真实访客 IP。需要把 CDN/反代的出口 IP 段加入“可信代理 IP / CIDR”。

3. CIDR 写法错误。  
   正确示例：

```text
8.8.8.0/24
192.168.1.0/24
10.0.0.0/8
```

## 日志

日志位置：

```text
logs/access-YYYY-MM-DD.log
```

每一行是一条 JSON，包含：

- 访问时间
- 匹配 IP
- `REMOTE_ADDR`
- `X-Forwarded-For`
- `CF-Connecting-IP`
- 设备、系统、浏览器
- 访问路径
- 来源
- User-Agent
- 是否符合条件
- 最终跳转 URL

## 注意

- 测试阶段默认使用 `302` 跳转，避免浏览器缓存。
- 后台密码只在 `index.php` 顶部配置，请务必修改默认密码。
- `data` 和 `logs` 目录需要 PHP 有写入权限。
