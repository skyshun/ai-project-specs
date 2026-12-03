<?php
declare(strict_types=1);

/**
 * ShowDoc 开放 API 推送客户端
 * 存放路径建议：expert-system/scripts/ShowDocClient.php
 */
class ShowDocClient
{
    private string $apiUrl;
    private string $apiKey;
    private string $apiToken;
    private bool $verifySsl;

    public function __construct(
        string $apiUrl,
        string $apiKey,
        string $apiToken,
        bool $verifySsl = true
    ) {
        $this->apiUrl    = rtrim($apiUrl, '/');
        $this->apiKey    = $apiKey;
        $this->apiToken  = $apiToken;
        $this->verifySsl = $verifySsl;
    }

    /**
     * 创建或覆盖更新单个接口文档页面
     *
     * @param string $catName     目录路径，支持多级，如 "专家端/专家信息填报"
     * @param string $pageTitle   页面标题，同目录下唯一标识（重复即更新）
     * @param string $pageContent Markdown 格式的接口文档正文
     * @param int    $sNumber     排序号，默认 99
     * @return array{success: bool, error_code: int, message: string}
     */
    public function pushPage(
        string $catName,
        string $pageTitle,
        string $pageContent,
        int $sNumber = 99
    ): array {
        $payload = [
            'api_key'      => $this->apiKey,
            'api_token'    => $this->apiToken,
            'cat_name'     => $catName,
            'page_title'   => $pageTitle,
            'page_content' => $pageContent,
            's_number'     => $sNumber,
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->apiUrl,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl, // 内网自签名 HTTPS 证书可通过构造参数关闭校验
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded; charset=utf-8',
            ],
        ]);

        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return [
                'success'    => false,
                'error_code' => $httpCode ?: -1,
                'message'    => "HTTP请求异常: {$curlErr} (HTTP {$httpCode})",
            ];
        }

        $result = json_decode($response, true);
        if (!is_array($result)) {
            return [
                'success'    => false,
                'error_code' => -2,
                'message'    => "ShowDoc 返回非 JSON 响应: {$response}",
            ];
        }

        // ShowDoc 约定 error_code === 0 为推送成功
        $errorCode = (int)($result['error_code'] ?? -1);
        return [
            'success'    => $errorCode === 0,
            'error_code' => $errorCode,
            'message'    => $errorCode === 0 ? '推送成功' : ($result['error_message'] ?? '未知业务错误'),
        ];
    }
}


/*

请求参考示例和推送内容示例如下（推送内容按照每个功能点进行）：

// ============================================================================
// CLI 调用测试示例（运行: php ShowDocClient.php）
// ============================================================================
if (PHP_SAPI === 'cli' && basename(__FILE__) === basename($_SERVER['argv'][0] ?? '')) {
    // 建议从环境变量读取，避免密钥硬编码
    $url   = getenv('SHOWDOC_URL') ?: 'https://www.showdoc.com.cn/server/api/item/updateByApi';
    $key   = getenv('SHOWDOC_API_KEY') ?: '请替换为你的api_key';
    $token = getenv('SHOWDOC_API_TOKEN') ?: '请替换为你的api_token';

    $client = new ShowDocClient($url, $key, $token);

    // 模拟推送一条《专家库管理系统》接口文档
    $markdownContent = <<<'MD'
**简要描述：**
- 经办人配置筛选条件与回避名单后，触发伪随机抽取主选与候补专家

**请求URL：**
- `POST /api/admin/extract/tasks/{task_id}/draw`

**Header 鉴权：**
- `Authorization: Bearer {jwt_token}`（角色要求：`operator` / `super_admin`）

**请求参数：**

| 参数名 | 必选 | 类型 | 说明 |
| :--- | :--- | :--- | :--- |
| task_id | 是 | int | 抽取任务ID（路径参数） |
| force_redraw | 否 | bool | 是否在待复核状态下重新抽取（默认 false） |

**返回示例：**

```json
{
  "code": 200,
  "msg": "success",
  "data": {
    "task_id": 1001,
    "random_seed": "a8f92c1e4b703d61",
    "candidate_pool_size": 42,
    "main_list": [
      {
        "item_id": 501,
        "expert_id": 88,
        "name": "张明远",
        "work_unit": "市财政投资评审中心",
        "title": "副高级",
        "sort_order": 1
      }
    ],
    "backup_list": []
  }
}

 */