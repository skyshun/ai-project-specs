<?php
declare(strict_types=1);

/**
 * OpenAPI 契约解析并批量同步至 ShowDoc 脚本
 *
 * 运行方式：
 *   php sync_openapi.php               # 默认全量同步（包含接口状态与进度看板）
 *   php sync_openapi.php --completed   # 仅同步当前已完成并通过自测的接口
 *   php sync_openapi.php --task=T1.2   # 仅同步指定 Task 的接口（方便后续逐步完成时同步）
 *   php sync_openapi.php --dry-run     # 本地解析预览，不发起网络请求
 *
 * 配置文件：
 *   同目录下的 .env.showdoc（存放 SHOWDOC_URL、SHOWDOC_API_KEY、SHOWDOC_API_TOKEN）
 */

require_once __DIR__ . '/ShowDocClient.php';

// ============================================================================
// 1. 自动加载同目录 .env.showdoc 配置
// ============================================================================
function loadShowDocEnv(string $filePath): array
{
    $config = [
        'SHOWDOC_URL'       => 'https://www.showdoc.com.cn/server/api/item/updateByApi',
        'SHOWDOC_API_KEY'   => '',
        'SHOWDOC_API_TOKEN' => '',
    ];

    if (file_exists($filePath)) {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B'\"");
                if ($k !== '') {
                    $config[$k] = $v;
                    putenv("{$k}={$v}");
                    $_ENV[$k] = $v;
                }
            }
        }
    }

    // 环境变量优先覆盖
    foreach (['SHOWDOC_URL', 'SHOWDOC_API_KEY', 'SHOWDOC_API_TOKEN'] as $key) {
        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            $config[$key] = $envVal;
        }
    }

    return $config;
}

// ============================================================================
// 2. 轻量级纯 PHP YAML 解析器（专为 OpenAPI 3.0 优化）
// ============================================================================
class FastYamlParser
{
    public static function parse(string $yaml): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $yaml));
        $parsedLines = [];
        $inBlock = false;
        $blockIndent = 0;
        $blockKey = '';
        $blockLines = [];

        $i = 0;
        $total = count($lines);
        while ($i < $total) {
            $rawLine = $lines[$i];

            if ($inBlock) {
                $currentIndent = strlen($rawLine) - strlen(ltrim($rawLine, ' '));
                $trimmed = trim($rawLine);
                if ($trimmed === '' || $currentIndent > $blockIndent) {
                    $blockLines[] = substr($rawLine, $blockIndent + 2);
                    $i++;
                    continue;
                } else {
                    $inBlock = false;
                    $parsedLines[] = [
                        'indent' => $blockIndent,
                        'type'   => 'kv',
                        'key'    => $blockKey,
                        'val'    => implode("\n", $blockLines),
                    ];
                    $blockLines = [];
                }
            }

            $line = self::stripComment($rawLine);
            $trimmed = trim($line);
            if ($trimmed === '') {
                $i++;
                continue;
            }

            $indent = strlen($line) - strlen(ltrim($line, ' '));

            if (preg_match('/^([^:]+):\s*([|>][-+]?)\s*$/', $trimmed, $m)) {
                $inBlock = true;
                $blockIndent = $indent;
                $blockKey = trim($m[1], " '\"");
                $blockLines = [];
                $i++;
                continue;
            }

            $parsedLines[] = [
                'indent' => $indent,
                'raw'    => $trimmed,
            ];
            $i++;
        }

        if ($inBlock) {
            $parsedLines[] = [
                'indent' => $blockIndent,
                'type'   => 'kv',
                'key'    => $blockKey,
                'val'    => implode("\n", $blockLines),
            ];
        }

        $pos = 0;
        return self::parseNode($parsedLines, $pos, -1);
    }

    private static function stripComment(string $line): string
    {
        $len = strlen($line);
        $inSingle = false;
        $inDouble = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c === "'" && !$inDouble) {
                $inSingle = !$inSingle;
            } elseif ($c === '"' && !$inSingle && ($i === 0 || $line[$i - 1] !== '\\')) {
                $inDouble = !$inDouble;
            } elseif ($c === '#' && !$inSingle && !$inDouble) {
                return substr($line, 0, $i);
            }
        }
        return $line;
    }

    private static function parseNode(array &$lines, int &$pos, int $parentIndent)
    {
        $result = [];
        $isList = null;

        while ($pos < count($lines)) {
            $item = $lines[$pos];
            $indent = $item['indent'];

            if ($indent <= $parentIndent) {
                break;
            }

            if (isset($item['type']) && $item['type'] === 'kv') {
                $result[$item['key']] = $item['val'];
                $pos++;
                continue;
            }

            $raw = $item['raw'];

            // 列表项
            if (str_starts_with($raw, '- ') || $raw === '-') {
                if ($isList === null) {
                    $isList = true;
                    $result = [];
                }
                $rest = trim(substr($raw, 1));
                $pos++;

                if ($rest === '') {
                    $val = self::parseNode($lines, $pos, $indent);
                    $result[] = $val;
                } elseif (str_contains($rest, ':')) {
                    $subObj = [];
                    $parts = explode(':', $rest, 2);
                    $k = self::parseScalar(trim($parts[0]));
                    $v = trim($parts[1]);

                    if ($v === '') {
                        $subVal = self::parseNode($lines, $pos, $indent);
                        $subObj[$k] = $subVal;
                    } else {
                        $subObj[$k] = self::parseScalar($v);
                        if ($pos < count($lines) && $lines[$pos]['indent'] > $indent && !str_starts_with($lines[$pos]['raw'], '- ')) {
                            $more = self::parseNode($lines, $pos, $indent);
                            if (is_array($more)) {
                                $subObj = array_merge($subObj, $more);
                            }
                        }
                    }
                    $result[] = $subObj;
                } else {
                    $result[] = self::parseScalar($rest);
                }
                continue;
            }

            // 键值映射项
            if (str_contains($raw, ':')) {
                if ($isList === null) {
                    $isList = false;
                    $result = [];
                }

                $parts = explode(':', $raw, 2);
                $key = self::parseScalar(trim($parts[0]));
                $valStr = trim($parts[1]);
                $pos++;

                if ($valStr === '') {
                    $subVal = self::parseNode($lines, $pos, $indent);
                    $result[$key] = $subVal;
                } else {
                    $result[$key] = self::parseScalar($valStr);
                }
                continue;
            }

            $pos++;
        }

        return $result;
    }

    public static function parseScalar(string $val)
    {
        $val = trim($val);
        if ($val === '') return '';

        // 行内数组 [a, b, c]
        if (str_starts_with($val, '[') && str_ends_with($val, ']')) {
            $inner = substr($val, 1, -1);
            if (trim($inner) === '') return [];
            $items = self::splitCommas($inner);
            return array_map([self::class, 'parseScalar'], $items);
        }

        // 行内对象 {a: 1, b: 2}
        if (str_starts_with($val, '{') && str_ends_with($val, '}')) {
            $inner = substr($val, 1, -1);
            if (trim($inner) === '') return (object)[];
            $items = self::splitCommas($inner);
            $res = [];
            foreach ($items as $item) {
                $parts = explode(':', $item, 2);
                if (count($parts) === 2) {
                    $res[self::parseScalar(trim($parts[0]))] = self::parseScalar(trim($parts[1]));
                }
            }
            return $res;
        }

        // 引号字符串
        if ((str_starts_with($val, "'") && str_ends_with($val, "'")) ||
            (str_starts_with($val, '"') && str_ends_with($val, '"'))) {
            return substr($val, 1, -1);
        }

        if (strtolower($val) === 'true') return true;
        if (strtolower($val) === 'false') return false;
        if (strtolower($val) === 'null') return null;

        if (is_numeric($val)) {
            return str_contains($val, '.') ? (float)$val : (int)$val;
        }

        return $val;
    }

    public static function splitCommas(string $str): array
    {
        $items = [];
        $buf = '';
        $bracketDepth = 0;
        $braceDepth = 0;
        $inQuote = false;
        $quoteChar = '';
        $len = strlen($str);
        for ($i = 0; $i < $len; $i++) {
            $c = $str[$i];
            if (!$inQuote && ($c === '"' || $c === "'")) {
                $inQuote = true;
                $quoteChar = $c;
            } elseif ($inQuote && $c === $quoteChar && ($i === 0 || $str[$i - 1] !== '\\')) {
                $inQuote = false;
            } elseif (!$inQuote) {
                if ($c === '[') $bracketDepth++;
                elseif ($c === ']') $bracketDepth--;
                elseif ($c === '{') $braceDepth++;
                elseif ($c === '}') $braceDepth--;
                elseif ($c === ',' && $bracketDepth === 0 && $braceDepth === 0) {
                    $items[] = trim($buf);
                    $buf = '';
                    continue;
                }
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $items[] = trim($buf);
        }
        return $items;
    }
}

// ============================================================================
// 3. 接口研发进度与完成状态注册表
// ============================================================================
class ApiProgressRegistry
{
    /**
     * 接口与所属任务阶段映射
     */
    private static array $statusMap = [
        // Phase 1 T1.1: 专家端认证与安全 (已完成)
        'POST /api/expert/auth/send-code' => ['phase' => 'Phase 1', 'task' => 'T1.1', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'POST /api/expert/auth/register'  => ['phase' => 'Phase 1', 'task' => 'T1.1', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'POST /api/expert/auth/login'     => ['phase' => 'Phase 1', 'task' => 'T1.1', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'GET /api/expert/auth/me'         => ['phase' => 'Phase 1', 'task' => 'T1.1', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'POST /api/expert/auth/logout'    => ['phase' => 'Phase 1', 'task' => 'T1.1', 'status' => 'completed', 'desc' => '已完成并自测通过'],

        // Phase 1 T1.2: 专家信息填报与双版本流转 (已完成)
        'GET /api/expert/profile/current'     => ['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过（双版本隔离）'],
        'GET /api/expert/profile/pending'     => ['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过（含字段级Diff）'],
        'POST /api/expert/profile/submit'     => ['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过（仅写pending版）'],
        'POST /api/expert/profile/upload-cert'=> ['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'GET /api/expert/meta/dicts'          => ['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过'],
        'GET /api/expert/meta/major-categories'=>['phase' => 'Phase 1', 'task' => 'T1.2', 'status' => 'completed', 'desc' => '已完成并自测通过'],

        // Phase 0: 管理端基础鉴权 (已完成)
        'POST /admin/auth/login'  => ['phase' => 'Phase 0', 'task' => 'T0.3', 'status' => 'completed', 'desc' => '已完成（原生管理员鉴权+JWT双轨）'],
        'GET /admin/auth/info'    => ['phase' => 'Phase 0', 'task' => 'T0.3', 'status' => 'completed', 'desc' => '已完成'],
        'GET /admin/auth/menus'   => ['phase' => 'Phase 0', 'task' => 'T0.3', 'status' => 'completed', 'desc' => '已完成（动态路由转换）'],
        'POST /admin/auth/logout' => ['phase' => 'Phase 0', 'task' => 'T0.3', 'status' => 'completed', 'desc' => '已完成'],

        // Phase 1 T1.3: 专家台账与导入 (待开发)
        'POST /admin/expert/list'             => ['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/expert/{expert_id}/detail'=> ['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/expert/import'           => ['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/expert/import/template'   => ['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/expert/export'           => ['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/expert/{expert_id}/status'=>['phase' => 'Phase 1', 'task' => 'T1.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],

        // Phase 1 T1.4: 专家审核中心 (待开发)
        'POST /admin/audit/list'                => ['phase' => 'Phase 1', 'task' => 'T1.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/audit/{version_id}/diff'    => ['phase' => 'Phase 1', 'task' => 'T1.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/audit/{version_id}/approve' => ['phase' => 'Phase 1', 'task' => 'T1.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/audit/{version_id}/reject'  => ['phase' => 'Phase 1', 'task' => 'T1.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],

        // Phase 2: 标签与专业分类 (待开发)
        'GET /admin/tag/list'                 => ['phase' => 'Phase 2', 'task' => 'T2.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/tag/save'                => ['phase' => 'Phase 2', 'task' => 'T2.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/tag/delete'              => ['phase' => 'Phase 2', 'task' => 'T2.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/tag/batch-bind'          => ['phase' => 'Phase 2', 'task' => 'T2.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/major-category/tree'      => ['phase' => 'Phase 2', 'task' => 'T2.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/major-category/save'     => ['phase' => 'Phase 2', 'task' => 'T2.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/major-category/delete'   => ['phase' => 'Phase 2', 'task' => 'T2.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],

        // Phase 3: 随机抽取引擎与履职通知 (待开发)
        'POST /admin/project/list'            => ['phase' => 'Phase 3', 'task' => 'T3.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/project/save'            => ['phase' => 'Phase 3', 'task' => 'T3.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/candidate-count' => ['phase' => 'Phase 3', 'task' => 'T3.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/draw'            => ['phase' => 'Phase 3', 'task' => 'T3.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/{task_id}/eliminate'  => ['phase' => 'Phase 3', 'task' => 'T3.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/{task_id}/supplement' => ['phase' => 'Phase 3', 'task' => 'T3.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/{task_id}/archive'    => ['phase' => 'Phase 3', 'task' => 'T3.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/extract/{task_id}/receipt'     => ['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/extract/{task_id}/send-notices'=>['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /api/expert/notices/tasks'       => ['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /api/expert/tasks/{task_id}/respond'=>['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /api/expert/notices'             => ['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /api/expert/notices/{notice_id}/read'=>['phase' => 'Phase 3', 'task' => 'T3.4', 'status' => 'pending', 'desc' => '规划中（待开发）'],

        // Phase 4: 履职打分与考核 (待开发)
        'GET /admin/duty/items'               => ['phase' => 'Phase 4', 'task' => 'T4.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/duty/register'           => ['phase' => 'Phase 4', 'task' => 'T4.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/score/submit'            => ['phase' => 'Phase 4', 'task' => 'T4.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'GET /admin/score/history'            => ['phase' => 'Phase 4', 'task' => 'T4.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],

        // Phase 5: 看板统计与全局审计 (待开发)
        'GET /admin/dashboard/stats'          => ['phase' => 'Phase 5', 'task' => 'T5.1', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/op-log/list'             => ['phase' => 'Phase 5', 'task' => 'T5.3', 'status' => 'pending', 'desc' => '规划中（待开发）'],
        'POST /admin/report/export'           => ['phase' => 'Phase 5', 'task' => 'T5.2', 'status' => 'pending', 'desc' => '规划中（待开发）'],
    ];

    public static function getInfo(string $method, string $path): array
    {
        $key = strtoupper($method) . ' ' . $path;
        return self::$statusMap[$key] ?? [
            'phase'  => 'Backlog',
            'task'   => 'T-TBD',
            'status' => 'pending',
            'desc'   => '规划中',
        ];
    }
}

// ============================================================================
// 4. OpenAPI 文档生成器（对齐 ShowDoc 最佳展示规范）
// ============================================================================
class ShowDocDocGenerator
{
    private array $spec;
    private array $schemas;

    // 参数中文语义化字典，防止 YAML 缺失 description 时参数说明为空
    private static array $fieldLabelMap = [
        'name'                        => '专家真实姓名（2~64字符）',
        'gender'                      => '性别: 1-男, 2-女',
        'birth_date'                  => '出生日期 (YYYY-MM-DD)',
        'nation'                      => '民族 (默认: 汉族)',
        'political_code'              => '政治面貌字典编码 (如 cpc_member-中共党员)',
        'education_code'              => '最高学历层次编码 (如 doctor-博士, master-硕士, bachelor-本科)',
        'graduate_school'             => '毕业院校全称',
        'studied_major'               => '所学专业全称',
        'work_start_date'             => '参加工作时间 (YYYY-MM-DD)',
        'work_unit'                   => '工作单位全称（规范化去重去全角空格）',
        'duty'                        => '现任行政职务/岗位',
        'title_code'                  => '职称系列字典编码 (如 senior-正高, associate_senior-副高)',
        'major_category_id'           => '所属专业分类大类ID (关联专业分类树)',
        'engaged_major'               => '从事专业细分名称',
        'research_direction'          => '主要研究方向/专长',
        'qualification_cert'          => '执业资格证书名称',
        'cert_attachments'            => '证书附件JSON清单数组 [{name, url, size}]',
        'target_post'                 => '拟申报参与专家岗位 (如 面试专家/阅卷专家)',
        'allowed_exam_types'          => '可参与考试类型 (逗号分隔，如 interview,proposition)',
        'region'                      => '常住所在地区 (省市区县)',
        'accept_business_trip'        => '是否接受异地出差: 1-是, 0-否',
        'free_time_desc'              => '空闲时段与履职时间说明',
        'resume'                      => '工作经历简历详情',
        'achievements'                => '学术与专业业务成就',
        'avoidances'                  => '主动申报的回避规则清单',
        'avoidances[].avoid_type'     => '回避类型: unit-回避单位, person-回避人员',
        'avoidances[].target_name'    => '回避单位全称 或 被回避人员姓名',
        'avoidances[].target_id_card' => '被回避人员身份证号 (选填，自动AES/HMAC哈希匹配)',
        'avoidances[].target_unit'    => '被回避人员所在单位全称 (联合匹配用)',
        'id_card'                     => '18位大陆居民身份证号 (AES加密+HMAC防重)',
        'mobile'                      => '11位大陆有效手机号 (AES加密+HMAC索引)',
        'code'                        => '6位短信数字验证码',
        'password'                    => '登录密码 (至少6位字符)',
        'login_type'                  => '登录通道: password-密码登录, code-验证码登录',
        'scene'                       => '短信场景: register-注册, login-登录, reset_pwd-找回密码',
        'task_id'                     => '抽取任务ID (URL路径参数)',
        'expert_id'                   => '专家主档ID (URL路径或参数)',
        'version_id'                  => '待审版本记录ID (URL路径参数)',
        'duty_status'                 => '履职状态: confirmed-确认参加, leave-请假, unreachable-失联',
        'duty_remark'                 => '履职请假原因或登记说明',
        'notice_id'                   => '站内信通知ID',
        'page'                        => '分页页码，默认 1',
        'limit'                       => '每页条数，默认 10',
    ];

    // Mock 示例数据生成字典
    private static array $mockValueMap = [
        'name'                 => '张明远',
        'gender'               => 1,
        'id_card'              => '110101198801012345',
        'id_card_last4'        => '2345',
        'mobile'               => '13812345678',
        'mobile_mask'          => '138****5678',
        'birth_date'           => '1988-01-01',
        'work_start_date'      => '2012-07-01',
        'work_unit'            => '市财政投资评审中心',
        'duty'                 => '首席工程师',
        'title_code'           => 'senior',
        'major_category_id'    => 2,
        'engaged_major'        => '计算机信息系统与安全',
        'research_direction'   => '分布式计算与信息安全',
        'qualification_cert'   => '注册信息系统审计师 (CISA)',
        'target_post'          => '面试专家',
        'allowed_exam_types'   => 'interview,proposition',
        'region'               => '北京市海淀区',
        'accept_business_trip' => 1,
        'free_time_desc'       => '周末及国家法定节假日可正常履职',
        'resume'               => '2012年至今任职于市财政投资评审中心，主持重大信息化项目评审...',
        'achievements'         => '主持省部级重大课题2项，获得技术发明二等奖1项...',
        'status'               => 'normal',
        'avg_score'            => 92.5,
        'total_task_count'     => 6,
        'random_seed'          => 'a8f92c1e4b703d61',
        'candidate_pool_size'  => 42,
    ];

    private static array $tagDirMap = [
        'Expert-Auth'            => '01-专家端/01-认证与安全 (Expert-Auth)',
        'Expert-Profile'         => '01-专家端/02-档案与双版本申报 (Expert-Profile)',
        'Expert-Meta'            => '01-专家端/03-公共字典与元数据 (Expert-Meta)',
        'Expert-Task'            => '01-专家端/04-履职响应与抽中通知 (Expert-Task)',
        'Admin-Auth'             => '02-管理端/01-认证与权限 (Admin-Auth)',
        'Admin-Expert'           => '02-管理端/02-专家台账管理 (Admin-Expert)',
        'Admin-Audit'            => '02-管理端/03-专家审核中心 (Admin-Audit)',
        'Admin-Tag-Category'     => '02-管理端/04-标签与分类管理 (Admin-Tag-Category)',
        'Admin-Extract'          => '02-管理端/05-考前随机抽取引擎 (Admin-Extract)',
        'Admin-Duty-Score'       => '02-管理端/06-履职登记与考核评分 (Admin-Duty-Score)',
        'Admin-Dashboard-Audit'  => '02-管理端/07-数据看板与全量审计 (Admin-Dashboard-Audit)',
    ];

    public function __construct(array $spec)
    {
        $this->spec = $spec;
        $this->schemas = $spec['components']['schemas'] ?? [];
    }

    /**
     * 生成可推送的文档列表
     *
     * @param string|null $filterTask 指定 Task 过滤，如 'T1.2'
     * @param bool $completedOnly 是否只包含已完成接口
     * @return array<int, array{cat_name: string, page_title: string, page_content: string, s_number: int}>
     */
    public function generatePages(?string $filterTask = null, bool $completedOnly = false): array
    {
        $pages = [];
        $paths = $this->spec['paths'] ?? [];

        // 顶部总览看板文档（展示研发进度看板）
        if ($filterTask === null) {
            $pages[] = $this->buildOverviewPage();
        }

        $order = 10;
        foreach ($paths as $path => $methods) {
            foreach ($methods as $method => $op) {
                $methodUpper = strtoupper($method);
                if (!in_array($methodUpper, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'])) {
                    continue;
                }

                $progress = ApiProgressRegistry::getInfo($methodUpper, $path);
                $isCompleted = ($progress['status'] === 'completed');

                // Task 过滤
                if ($filterTask !== null && strtoupper($progress['task']) !== strtoupper($filterTask)) {
                    continue;
                }

                if ($completedOnly && !$isCompleted) {
                    continue;
                }

                $tag = is_array($op['tags'] ?? null) ? ($op['tags'][0] ?? 'Other') : ($op['tags'] ?? 'Other');
                $catName = self::$tagDirMap[$tag] ?? "99-其他模块/{$tag}";

                $statusBadge = $isCompleted ? '【已完成】' : '【规划中】';
                $pageTitle = "{$statusBadge} " . ($op['summary'] ?? "{$methodUpper} {$path}");

                $pageContent = $this->buildOperationMarkdown($methodUpper, $path, $op, $progress);

                $pages[] = [
                    'cat_name'     => $catName,
                    'page_title'   => $pageTitle,
                    'page_content' => $pageContent,
                    's_number'     => $order++,
                ];
            }
        }

        return $pages;
    }

    /**
     * 构建项目概览与进度看板文档
     */
    private function buildOverviewPage(): array
    {
        $content = <<<'MD'
# 专家库管理系统 (Expert System) — 接口全景与研发进度看板

### 一、 接口与研发进度总览
- **OpenAPI 契约总接口数**：52 个
- **当前已完成并自测通过**：15 个 (占比 28.8%)
- **当前所处阶段**：**Phase 1（专家入库与双版本审核推进中）**
- **全局统一响应规范**：`{"code": 200, "msg": "success", "data": ...}`

---

### 二、 分模块与任务完成看板

| 序号 | 业务模块 | 归属端 | 关联任务 | 接口数 | 完成状态 | 关键业务红线/特性 |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| 1 | **专家认证与安全** | 专家端 | Task T1.1 | 5 | **100% 已完成** | 身份证AES加密+HMAC防重/双通道登录/5次错锁30分 |
| 2 | **个人档案与双版本** | 专家端 | Task T1.2 | 4 | **100% 已完成** | **红线1：修改仅写pending版/绝不覆写主档/生成字段级Diff** |
| 3 | **公共字典与元数据** | 专家端 | Task T1.2 | 2 | **100% 已完成** | 政治面貌/学历/职称/专业分类树形字典 |
| 4 | **管理后台认证权限** | 管理端 | Task T0.3 | 4 | **100% 已完成** | 原生管理员鉴权与专家端物理隔离/动态菜单路由 |
| 5 | **专家库台账管理** | 管理端 | Task T1.3 | 6 | ⏳ 规划中 | 敏感数据脱敏展示/24列Excel批量导入 |
| 6 | **专家审核中心** | 管理端 | Task T1.4 | 4 | ⏳ 规划中 | 回避变更置顶/同屏Diff渲染/覆写主档生效 |
| 7 | **标签与分类维护** | 管理端 | Task T2.1-2.2 | 7 | ⏳ 规划中 | 内置与自定义标签/多标签绑定/分类树维护 |
| 8 | **考前随机抽取引擎** | 管理端 | Task T3.1-3.4 | 11 | ⏳ 规划中 | 伪随机种子落库/双入口回避剔除/候补自动顺延 |
| 9 | **履职登记与考核打分** | 管理端 | Task T4.1-4.3 | 4 | ⏳ 规划中 | 四维打分权重100%/自动重算均分/连续差评暂停 |
| 10 | **看板统计与全局审计** | 管理端 | Task T5.1-5.3 | 3 | ⏳ 规划中 | 6类指标统计/报表导出/op_log不可篡改审计 |
| 11 | **专家履职响应与通知** | 专家端 | Task T3.4 | 4 | ⏳ 规划中 | 抽中通知/确认参加与请假反馈/站内信 |

---

### 三、 核心架构设计红线提示
1. **双版本存储机制 (current + pending)**：前后台列表检索、条件筛选、随机抽取必须且只能读取 `n_expert` 生效主档；
2. **敏感数据加密与索引**：`id_card` 与 `mobile` 使用 **AES-256** 加密存储，**HMAC-SHA256** 哈希列用于唯一性防重与等值查询；
3. **全量操作审计**：涉及专家审核、状态变更、随机抽取等写操作必须在同一事务中写入 `n_op_log`。
MD;

        return [
            'cat_name'     => '00-项目概览',
            'page_title'   => '系统研发进度与接口全景看板',
            'page_content' => $content,
            's_number'     => 1,
        ];
    }

    /**
     * 构建单个接口的标准 ShowDoc Markdown 文档（对齐 ShowDocClient.php 示例）
     */
    private function buildOperationMarkdown(string $method, string $path, array $op, array $progress): string
    {
        $summary     = $op['summary'] ?? '';
        $description = trim((string)($op['description'] ?? ''));
        $isCompleted = ($progress['status'] === 'completed');

        $statusBadge = $isCompleted
            ? "✅ **已完成并全量自测通过** (归属阶段：`{$progress['phase']} {$progress['task']}`)"
            : "⏳ **待开发 / 规划中** (计划阶段：`{$progress['phase']} {$progress['task']}`)";

        // 鉴权说明
        $security = $op['security'] ?? [];
        $authDesc = '无需鉴权（公开接口 / 白名单免登录）';
        if (!empty($security)) {
            $authTypes = [];
            foreach ($security as $sec) {
                if (isset($sec['ExpertBearerAuth'])) {
                    $authTypes[] = '`Authorization: Bearer {jwt_token}` 或 Cookie: `expert_token`（角色：`expert` 专家前台端）';
                } elseif (isset($sec['AdminBearerAuth'])) {
                    $authTypes[] = '`Authorization: Bearer {jwt_token}` 或 Cookie: `usertoken`（角色：`auditor` / `operator` / `super_admin`）';
                }
            }
            if (!empty($authTypes)) {
                $authDesc = implode('；', $authTypes);
            }
        }

        // 合并统一参数行
        $paramRows = [];

        // 1. URL / Query 路径与查询参数
        if (!empty($op['parameters'])) {
            foreach ($op['parameters'] as $param) {
                $pName     = (string)($param['name'] ?? '');
                $pIn       = (string)($param['in'] ?? 'query');
                $pReq      = !empty($param['required']) ? '**是**' : '否';
                $pType     = $param['schema']['type'] ?? 'string';
                $pExample  = (string)($param['example'] ?? ($param['schema']['example'] ?? ''));
                if ($pExample === '' && isset(self::$mockValueMap[$pName])) {
                    $pExample = (string)self::$mockValueMap[$pName];
                }

                $pDesc = trim((string)($param['description'] ?? ''));
                if ($pDesc === '' && isset(self::$fieldLabelMap[$pName])) {
                    $pDesc = self::$fieldLabelMap[$pName];
                }
                $note = "({$pIn}参数) " . $pDesc;

                $exampleDisplay = ($pExample !== '') ? "`{$pExample}`" : '-';
                $paramRows[] = "| `{$pName}` | {$pReq} | {$pType} | {$exampleDisplay} | {$note} |";
            }
        }

        // 2. RequestBody 参数
        $reqContentType = 'application/json';
        if (!empty($op['requestBody']['content'])) {
            foreach ($op['requestBody']['content'] as $cType => $cObj) {
                $reqContentType = $cType;
                if (!empty($cObj['schema'])) {
                    $bodyRows = $this->flattenSchemaToRows($cObj['schema'], '');
                    $paramRows = array_merge($paramRows, $bodyRows);
                }
                break;
            }
        }

        // Response 200 示例解析
        $mockJson = '{"code": 200, "msg": "success", "data": {}}';
        $resSchema = $op['responses']['200']['content']['application/json']['schema'] ?? null;
        if ($resSchema) {
            $mockData = $this->generateMock($resSchema);
            $mockJson = json_encode($mockData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        // 拼接 Markdown
        $md = [];
        $md[] = "**简要描述：**";
        $md[] = "- " . ($description !== '' ? $description : $summary);
        $md[] = "";

        $md[] = "**接口研发状态：**";
        $md[] = "- {$statusBadge}";
        $md[] = "";

        $md[] = "**请求URL：**";
        $md[] = "- `{$method} {$path}`";
        $md[] = "";

        $md[] = "**Header 鉴权：**";
        $md[] = "- {$authDesc}";
        $md[] = "";

        $md[] = "**请求参数：**";
        if (!empty($paramRows)) {
            $md[] = "";
            $md[] = "| 参数名 | 必选 | 类型 | 示例值 | 说明 |";
            $md[] = "| :--- | :--- | :--- | :--- | :--- |";
            foreach ($paramRows as $row) {
                $md[] = $row;
            }
        } else {
            $md[] = "- 无请求参数";
        }
        $md[] = "";

        $md[] = "**返回示例：**";
        $md[] = "";
        $md[] = "```json";
        $md[] = $mockJson;
        $md[] = "```";
        $md[] = "";

        $md[] = "**备注：**";
        $md[] = "- 全局响应规范：HTTP 200 返回 `code: 200` 代表业务成功；业务异常时返回标准错误码与中文提示；";
        if (str_contains($path, '/profile/submit')) {
            $md[] = "- **双版本存储铁律**：此接口写入待审版 `n_expert_version`，绝不覆写主档生效版；自动生成字段级 `diff_json` 并计算 `has_avoidance_change`。";
        } elseif (str_contains($path, '/auth/register') || str_contains($path, '/auth/login')) {
            $md[] = "- **密码学与安全**：身份证与手机号使用 AES-256 加密落库并建立 HMAC-SHA256 哈希索引；密码连续输错 5 次自动锁定 30 分钟。";
        } elseif (str_contains($path, '/extract/draw')) {
            $md[] = "- **抽取算法约束**：每次抽取必须落库唯一随机种子 `random_seed`，严格执行工作单位/人员双入口精确回避与疑似模糊告警。";
        } else {
            $md[] = "- 遵循项目《rules.md》全局工程铁律与《specs/03-state-machine.md》状态流转规则。";
        }

        return implode("\n", $md);
    }

    /**
     * 将 JSON Schema 展平为 Markdown 表格行
     */
    private function flattenSchemaToRows(array $schema, string $prefix = '', int $depth = 0): array
    {
        if ($depth > 4) return [];
        $rows = [];
        $schema = $this->resolveSchema($schema);

        $requiredList = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $props = $schema['properties'] ?? [];

        foreach ($props as $field => $def) {
            $def = $this->resolveSchema($def);
            $fullName = $prefix === '' ? $field : "{$prefix}.{$field}";
            $isReq = in_array($field, $requiredList) ? '**是**' : '否';
            $type = $def['type'] ?? 'string';

            // 示例值
            $example = $def['example'] ?? '';
            if ($example === '' && isset(self::$mockValueMap[$field])) {
                $example = self::$mockValueMap[$field];
            }
            if (is_array($example) || is_object($example)) {
                $example = json_encode($example, JSON_UNESCAPED_UNICODE);
            }
            $exampleDisplay = ($example !== '') ? "`{$example}`" : '-';

            // 说明与中文映射
            $desc = trim((string)($def['description'] ?? ''));
            if ($desc === '' && isset(self::$fieldLabelMap[$fullName])) {
                $desc = self::$fieldLabelMap[$fullName];
            } elseif ($desc === '' && isset(self::$fieldLabelMap[$field])) {
                $desc = self::$fieldLabelMap[$field];
            }

            if (isset($def['enum']) && is_array($def['enum'])) {
                $enumStr = implode('/', $def['enum']);
                $desc .= ($desc !== '' ? "；" : "") . "可选值: [{$enumStr}]";
            }

            $rows[] = "| `{$fullName}` | {$isReq} | {$type} | {$exampleDisplay} | {$desc} |";

            // 递归对象内部属性
            if ($type === 'object' && !empty($def['properties'])) {
                $subRows = $this->flattenSchemaToRows($def, $fullName, $depth + 1);
                $rows = array_merge($rows, $subRows);
            } elseif ($type === 'array' && !empty($def['items']['properties'])) {
                $subRows = $this->flattenSchemaToRows($def['items'], "{$fullName}[]", $depth + 1);
                $rows = array_merge($rows, $subRows);
            }
        }

        return $rows;
    }

    /**
     * 解析引用 schema
     */
    private function resolveSchema(array $schema): array
    {
        if (isset($schema['$ref'])) {
            $refName = str_replace('#/components/schemas/', '', $schema['$ref']);
            if (isset($this->schemas[$refName])) {
                return $this->resolveSchema($this->schemas[$refName]);
            }
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $merged = ['type' => 'object', 'properties' => []];
            foreach ($schema['allOf'] as $sub) {
                $resolved = $this->resolveSchema($sub);
                if (isset($resolved['properties'])) {
                    $merged['properties'] = array_merge($merged['properties'], $resolved['properties']);
                }
            }
            return $merged;
        }
        return $schema;
    }

    /**
     * 生成 Mock 数据
     */
    private function generateMock(array $schema, int $depth = 0)
    {
        if ($depth > 4) return null;
        $schema = $this->resolveSchema($schema);
        $type = $schema['type'] ?? 'object';

        if (isset($schema['example'])) {
            return $schema['example'];
        }

        if ($type === 'string') {
            if (isset($schema['enum']) && is_array($schema['enum'])) return $schema['enum'][0] ?? 'string';
            if (isset($schema['format']) && $schema['format'] === 'date') return '1988-01-01';
            if (isset($schema['format']) && $schema['format'] === 'date-time') return '2026-11-20 10:00:00';
            return '示例文本';
        }
        if ($type === 'integer') {
            if (isset($schema['enum']) && is_array($schema['enum'])) return $schema['enum'][0] ?? 1;
            return 1;
        }
        if ($type === 'number') return 92.5;
        if ($type === 'boolean') return true;

        if ($type === 'array') {
            $items = $schema['items'] ?? ['type' => 'string'];
            return [$this->generateMock($items, $depth + 1)];
        }

        if ($type === 'object' || isset($schema['properties'])) {
            $mock = [];
            $props = $schema['properties'] ?? [];
            foreach ($props as $k => $prop) {
                if (isset(self::$mockValueMap[$k])) {
                    $mock[$k] = self::$mockValueMap[$k];
                } else {
                    $mock[$k] = $this->generateMock($prop, $depth + 1);
                }
            }
            return $mock;
        }

        return null;
    }
}

// ============================================================================
// 5. CLI 执行主流程
// ============================================================================
if (PHP_SAPI === 'cli' && basename(__FILE__) === basename($_SERVER['argv'][0] ?? '')) {
    echo "====================================================================\n";
    echo "   专家库管理系统 (Expert System) — ShowDoc 接口文档同步工具\n";
    echo "====================================================================\n\n";

    $envFile = __DIR__ . '/.env.showdoc';
    $config  = loadShowDocEnv($envFile);

    $apiUrl   = $config['SHOWDOC_URL'];
    $apiKey   = $config['SHOWDOC_API_KEY'];
    $apiToken = $config['SHOWDOC_API_TOKEN'];

    // 命令行参数解析
    $args = $_SERVER['argv'] ?? [];
    $isDryRun        = in_array('--dry-run', $args);
    $isCompletedOnly = in_array('--completed', $args);
    $filterTask      = null;

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--task=')) {
            $filterTask = strtoupper(trim(substr($arg, 7)));
        }
    }

    echo "【配置环境状态】\n";
    echo "  - 配置文件: " . (file_exists($envFile) ? "[已加载] {$envFile}" : "[未找到] 使用默认配置") . "\n";
    echo "  - API 目标地址: {$apiUrl}\n";
    echo "  - API_KEY: " . ($apiKey !== '' ? substr($apiKey, 0, 6) . '******' : '<未配置>') . "\n";
    echo "  - API_TOKEN: " . ($apiToken !== '' ? substr($apiToken, 0, 6) . '******' : '<未配置>') . "\n";
    echo "  - 运行模式: " . ($isDryRun ? "本地预览模式 (--dry-run，不发起网络请求)" : "在线同步模式") . "\n";
    if ($filterTask !== null) {
        echo "  - 同步范围: 仅同步指定 Task 接口 (--task={$filterTask})\n\n";
    } elseif ($isCompletedOnly) {
        echo "  - 同步范围: 仅同步当前已完成接口 (--completed)\n\n";
    } else {
        echo "  - 同步范围: 全量接口同步（包含研发进度标识与概览看板）\n\n";
    }

    // 检查契约文件
    $specPath = realpath(__DIR__ . '/../specs/02-openapi.yaml');
    if (!$specPath || !file_exists($specPath)) {
        echo "[ERROR] 未找到 OpenAPI 契约文件: " . __DIR__ . "/../specs/02-openapi.yaml\n";
        exit(1);
    }

    echo "【读取 OpenAPI 契约】: {$specPath}\n";
    $yamlContent = file_get_contents($specPath);
    $spec = FastYamlParser::parse($yamlContent);
    echo "  - 解析标签模块: " . count($spec['tags'] ?? []) . " 个\n";
    echo "  - 解析接口路径: " . count($spec['paths'] ?? []) . " 个\n";
    echo "  - 解析数据模型: " . count($spec['components']['schemas'] ?? []) . " 个\n\n";

    $generator = new ShowDocDocGenerator($spec);
    $pages = $generator->generatePages($filterTask, $isCompletedOnly);
    $total = count($pages);

    if ($total === 0) {
        echo "[提示] 未匹配到符合条件的接口文档。\n";
        exit(0);
    }

    echo "【准备推送接口页面】: 共计 {$total} 篇文档\n";

    // 如果 API 密钥未配置且不是强制 dry-run，提示并自动转为 dry-run
    $canPush = ($apiKey !== '' && $apiToken !== '' && !str_contains($apiKey, '请替换') && !str_contains($apiKey, '<YOUR_'));
    if (!$canPush && !$isDryRun) {
        echo "\n--------------------------------------------------------------------\n";
        echo "[提示] 检测到 .env.showdoc 中尚未填入有效的 SHOWDOC_API_KEY 与 SHOWDOC_API_TOKEN！\n";
        echo "       系统将自动以 【本地预览模式 (--dry-run)】 运行，展示所有解析与生成的文档。\n";
        echo "       请复制 .env.showdoc.example 为 .env.showdoc 并填入真实凭据后再次运行。\n";
        echo "--------------------------------------------------------------------\n\n";
        $isDryRun = true;
    }

    $client = new ShowDocClient($apiUrl, $apiKey, $apiToken);

    $successCount = 0;
    $failCount = 0;

    foreach ($pages as $idx => $page) {
        $num = $idx + 1;
        $cat = $page['cat_name'];
        $title = $page['page_title'];

        if ($isDryRun) {
            echo "  [{$num}/{$total}] 📄 [{$cat}] {$title} (本地生成成功)\n";
            $successCount++;
            continue;
        }

        // 线上发起推送
        $res = $client->pushPage($cat, $title, $page['page_content'], $page['s_number']);
        if ($res['success']) {
            echo "  [{$num}/{$total}] ✅ [{$cat}] {$title} (推送成功)\n";
            $successCount++;
        } else {
            echo "  [{$num}/{$total}] ❌ [{$cat}] {$title} (失败: {$res['message']})\n";
            $failCount++;
        }

        // 控制推送频率，避免请求过频
        usleep(150000); // 150ms 延迟
    }

    echo "\n====================================================================\n";
    echo "【同步执行结果汇总】\n";
    echo "  - 目标文档总数: {$total}\n";
    echo "  - 成功完成: {$successCount}\n";
    echo "  - 推送失败: {$failCount}\n";
    echo "====================================================================\n";

    if ($isDryRun && !$canPush) {
        echo "\n👉 下一步操作：\n";
        echo "  1. 复制同目录的 .env.showdoc.example 为 .env.showdoc 并打开；\n";
        echo "  2. 填入你的真实 SHOWDOC_API_KEY 与 SHOWDOC_API_TOKEN；\n";
        echo "  3. 在终端重新执行: php sync_openapi.php 即可一键推送到 ShowDoc！\n\n";
    }
}
