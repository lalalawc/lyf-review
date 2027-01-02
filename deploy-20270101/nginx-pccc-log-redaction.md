# PCCC 确认 token 访问日志脱敏（生产未验收）

状态：代码侧已设 Referrer-Policy: no-referrer、Cache-Control: no-store，
token 数据库只存 hash，确认后跳转无 token URL。但 Web 服务器访问日志
默认记录原始请求 URL，确认链接里的 token 可能进 access.log。
本文件是配置样例，尚未在生产 Nginx/CDN 上实查验收（GPT 85ade70 P2-5）。

## Nginx 样例（需在 VM 上按现行 server 块适配后 nginx -t 再 reload）

```nginx
# 自定义日志格式：用 $uri（不含 query string）替代 $request，
# 避免 ?token=... 进日志。注意这会丢弃全部 query string 记录。
log_format lyf_no_query '$remote_addr - $remote_user [$time_local] '
                        '"$request_method $uri $server_protocol" '
                        '$status $body_bytes_sent "$http_referer" '
                        '"$http_user_agent"';

# 在 store.littleyellowflower.com 的 server 块内：
# access_log /var/log/nginx/lyf-access.log lyf_no_query;
```

如需保留非敏感 query 参数，改用 map 对 token 参数打码：

```nginx
map $request_uri $lyf_redacted_uri {
    ~^(?<path>[^?]*\?)(?<pre>.*&)?token=[^&]*(?<post>&.*)?$  "${path}${pre}token=REDACTED${post}";
    default $request_uri;
}
log_format lyf_redacted '$remote_addr - $remote_user [$time_local] '
                        '"$request_method $lyf_redacted_uri $server_protocol" '
                        '$status $body_bytes_sent "$http_referrer" '
                        '"$http_user_agent"';
```

## 验收步骤（父代理在 VM 做）
1. 备份现行 nginx 配置，应用上面任一方案，`nginx -t` 通过后 reload。
2. 用测试确认链接访问一次，grep access.log 确认 token 原文不在日志。
3. Cloudflare 侧日志/分析如开启，同样确认 query string 处理。
4. 历史日志中如已有 token，按保留期清理并记录（不打印 token 原文）。
