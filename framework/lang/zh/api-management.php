<?php
return [
 'title'=>'管理 API', 'contract'=>'設定與切換此執行個體的 API 存取。',
 'enabled'=>'开启', 'disabled'=>'关闭', 'state'=>'运行许可', 'revision'=>'版本', 'key'=>'签名密钥',
 'key_missing'=>'尚未准备', 'key_ready'=>'元数据已准备；开启和使用时验证密钥', 'key_operator'=>'已有已准入的操作员配置；开启时验证密钥',
 'key_blocked'=>'私有状态未确认。不会自动修复、替换或重试。',
 'boundary'=>'重新啟用 API 後，有效權杖可再次使用。',
 'password'=>'您当前的密码', 'confirm_enable'=>'確認 API 存取。', 'confirm_disable'=>'確認停用 API。',
 'confirm_key'=>'建立新的私密 API 簽署金鑰。',
 'enable'=>'验证并开启 API', 'enable_new'=>'新建 API 密钥并开启', 'disable'=>'关闭 API',
 'key_secret'=>'用戶端使用個人 API 權杖。',
 'notice_enabled'=>'API 许可已确认：开启。', 'notice_disabled'=>'API 许可已确认：关闭。', 'notice_unchanged'=>'API 状态已确认。',
];
