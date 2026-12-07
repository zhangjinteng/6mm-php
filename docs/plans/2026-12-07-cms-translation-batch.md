# CMS 同语言多原文批译

目标：内容与分类继续逐字段、逐语言记录进度，仅合并 Google v2 请求。

1. 在 `src/Cms/GoogleTranslationClient.php` 增加同格式文本数组请求；检查数量与顺序，拒绝残缺响应，保留原单条接口。
2. 在 `src/Cms/TranslationWorker.php` 按同任务、语言、格式领取有界批次；同一请求使用一个并发名额，保留每条记录的版本检查、重试与独立回写。
3. 在 Platform 的 `TranslationServicePostgresTest.php` 用隔离数据库和模拟 HTTP 检查分类、内容、HTML、异常响应和实际请求数；两个后台锁定同一份共享代码。无需迁移数据。
