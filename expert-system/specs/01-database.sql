-- ============================================================================
-- 专家库管理系统 (Expert System) 数据库建表与初始化脚本
-- 适用版本：MySQL 5.7+
-- 表前缀：n_
-- 字符集：utf8mb4 / utf8mb4_general_ci
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. 系统账号表 (n_account)
-- 说明：覆盖四类角色（expert-专家, auditor-审核管理员, operator-考试经办人, super_admin-超级管理员）
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_account`;
CREATE TABLE `n_account` (
  `account_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '账号ID',
  `username` varchar(64) NOT NULL COMMENT '登录账号(后台为工号/账号，专家端为加密手机号或脱敏标识)',
  `mobile_cipher` varchar(255) NOT NULL DEFAULT '' COMMENT '手机号(AES-256密文)',
  `mobile_hash` char(64) NOT NULL DEFAULT '' COMMENT '手机号(HMAC-SHA256哈希索引，用于精确检索与登录)',
  `password_hash` varchar(255) NOT NULL COMMENT '密码哈希(password_hash)',
  `real_name` varchar(64) NOT NULL DEFAULT '' COMMENT '真实姓名',
  `role_code` varchar(32) NOT NULL COMMENT '角色编码: expert/auditor/operator/super_admin',
  `expert_id` bigint(20) unsigned DEFAULT NULL COMMENT '关联专家主档ID(仅role_code=expert时有值)',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '账号状态: 1-正常, 0-禁用',
  `login_fail_count` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '连续登录失败次数',
  `locked_until` datetime DEFAULT NULL COMMENT '锁定截止时间(连续错5次锁定30分钟)',
  `last_login_time` datetime DEFAULT NULL COMMENT '最后登录时间',
  `last_login_ip` varchar(45) NOT NULL DEFAULT '' COMMENT '最后登录IP',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`account_id`),
  UNIQUE KEY `uk_username` (`username`),
  KEY `idx_mobile_hash` (`mobile_hash`),
  KEY `idx_expert_id` (`expert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='系统账号表';

-- ----------------------------------------------------------------------------
-- 2. 基础数据字典表 (n_sys_dict)
-- 说明：统一管理政治面貌、学历层次、职称系列、专业分类（支持树形多级）等
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_sys_dict`;
CREATE TABLE `n_sys_dict` (
  `dict_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '字典ID',
  `dict_type` varchar(32) NOT NULL COMMENT '字典类型: political/education/title/major_category/exam_type',
  `parent_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '父级ID(0为顶级，预留专业分类多级树)',
  `level` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '层级深度(1-一级, 2-二级)',
  `dict_code` varchar(64) NOT NULL COMMENT '字典编码',
  `dict_name` varchar(128) NOT NULL COMMENT '字典显示名称',
  `sort_order` int(11) NOT NULL DEFAULT '0' COMMENT '排序权重(升序)',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态: 1-启用, 0-停用',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`dict_id`),
  UNIQUE KEY `uk_type_code` (`dict_type`, `dict_code`),
  KEY `idx_type_parent` (`dict_type`, `parent_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='基础数据字典表';

-- ----------------------------------------------------------------------------
-- 3. 专家标签字典表 (n_tag)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_tag`;
CREATE TABLE `n_tag` (
  `tag_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '标签ID',
  `tag_name` varchar(64) NOT NULL COMMENT '标签名称(如: 命题专家/阅卷专家/面试专家)',
  `tag_type` varchar(32) NOT NULL DEFAULT 'custom' COMMENT '类型: system-内置不可删, custom-自定义',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态: 1-启用, 0-停用',
  `sort_order` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`tag_id`),
  UNIQUE KEY `uk_tag_name` (`tag_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家标签字典表';

-- ----------------------------------------------------------------------------
-- 4. 专家主档表 - 生效版 (n_expert)
-- 说明：严格存储当前已审核生效的数据；所有检索、抽取、导出仅读此表
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_expert`;
CREATE TABLE `n_expert` (
  `expert_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '专家主档ID',
  `name` varchar(64) NOT NULL COMMENT '姓名',
  `gender` tinyint(1) NOT NULL DEFAULT '1' COMMENT '性别: 1-男, 2-女',
  `id_card_cipher` varchar(255) NOT NULL COMMENT '身份证号(AES-256加密)',
  `id_card_hash` char(64) NOT NULL COMMENT '身份证号(HMAC-SHA256哈希，唯一业务键)',
  `id_card_last4` char(4) NOT NULL DEFAULT '' COMMENT '身份证号后4位(脱敏展示与人工核对)',
  `mobile_cipher` varchar(255) NOT NULL COMMENT '移动电话(AES-256加密)',
  `mobile_hash` char(64) NOT NULL COMMENT '移动电话(HMAC-SHA256哈希索引)',
  `mobile_mask` varchar(16) NOT NULL DEFAULT '' COMMENT '脱敏手机号(如 138****1234)',
  `birth_date` date DEFAULT NULL COMMENT '出生年月',
  `nation` varchar(32) NOT NULL DEFAULT '汉族' COMMENT '民族',
  `political_code` varchar(32) NOT NULL DEFAULT '' COMMENT '政治面貌字典编码',
  `education_code` varchar(32) NOT NULL DEFAULT '' COMMENT '学历层次字典编码',
  `graduate_school` varchar(128) NOT NULL DEFAULT '' COMMENT '毕业院校',
  `studied_major` varchar(128) NOT NULL DEFAULT '' COMMENT '所学专业',
  `work_start_date` date DEFAULT NULL COMMENT '参加工作时间',
  `work_unit` varchar(128) NOT NULL COMMENT '工作单位(规范化存储)',
  `duty` varchar(64) NOT NULL DEFAULT '' COMMENT '职务',
  `title_code` varchar(32) NOT NULL DEFAULT '' COMMENT '职称系列字典编码',
  `major_category_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '所属专业分类ID(关联n_sys_dict)',
  `engaged_major` varchar(128) NOT NULL DEFAULT '' COMMENT '从事专业细分名称',
  `research_direction` varchar(255) NOT NULL DEFAULT '' COMMENT '研究方向',
  `qualification_cert` varchar(255) NOT NULL DEFAULT '' COMMENT '执业资格证书名称',
  `cert_attachments` json DEFAULT NULL COMMENT '证书附件JSON数组([{name, url, size}])',
  `target_post` varchar(128) NOT NULL DEFAULT '' COMMENT '拟申报岗位',
  `allowed_exam_types` varchar(255) NOT NULL DEFAULT '' COMMENT '可参与考试类型(逗号分隔)',
  `region` varchar(128) NOT NULL DEFAULT '' COMMENT '所在地区',
  `accept_business_trip` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否接受异地出差: 1-是, 0-否',
  `free_time_desc` varchar(255) NOT NULL DEFAULT '' COMMENT '空闲时段说明',
  `resume` text COMMENT '工作简历',
  `achievements` text COMMENT '简要业绩成果',
  `status` varchar(32) NOT NULL DEFAULT 'pending_audit' COMMENT '专家状态: pending_audit-待审核, normal-正常, rejected-审核驳回, suspended-暂停抽取, blacklisted-黑名单, removed-已移出',
  `has_pending_version` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否有在途待审核修改版: 1-有, 0-无',
  `current_version_no` int(11) NOT NULL DEFAULT '1' COMMENT '当前生效版本号',
  `avg_score` decimal(4,1) NOT NULL DEFAULT '0.0' COMMENT '综合平均分(保留1位小数)',
  `total_task_count` int(11) NOT NULL DEFAULT '0' COMMENT '累计参与有效评分任务数',
  `consecutive_low_score` int(11) NOT NULL DEFAULT '0' COMMENT '连续低于60分差评次数',
  `last_profile_update_time` datetime DEFAULT NULL COMMENT '最后一次信息更新确认时间(超期提醒用)',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '入库创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`expert_id`),
  UNIQUE KEY `uk_id_card_hash` (`id_card_hash`),
  KEY `idx_mobile_hash` (`mobile_hash`),
  KEY `idx_status_major_score` (`status`, `major_category_id`, `avg_score`),
  KEY `idx_work_unit` (`work_unit`),
  KEY `idx_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家主档表(生效版)';

-- ----------------------------------------------------------------------------
-- 5. 专家信息变更与审核版本表 (n_expert_version)
-- 说明：双版本存储待审版及历史变更快照，永久存档审核记录与结构化Diff
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_expert_version`;
CREATE TABLE `n_expert_version` (
  `version_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '版本记录ID',
  `expert_id` bigint(20) unsigned NOT NULL COMMENT '关联专家ID',
  `version_no` int(11) NOT NULL COMMENT '版本号',
  `submit_type` varchar(32) NOT NULL COMMENT '提交类型: register-首次入库, import-批量导入, modify-信息变更',
  `snapshot_json` json NOT NULL COMMENT '完整表单快照JSON(含回避明细)',
  `diff_json` json DEFAULT NULL COMMENT '字段级高亮对比JSON([{field, label, old_val, new_val}])',
  `has_avoidance_change` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否包含回避信息变更(1-是，审核列表置顶标识)',
  `audit_status` varchar(32) NOT NULL DEFAULT 'pending' COMMENT '审核状态: pending-待审核, approved-通过, rejected-驳回',
  `auditor_id` bigint(20) unsigned DEFAULT NULL COMMENT '审核人账号ID',
  `audit_opinion` varchar(500) NOT NULL DEFAULT '' COMMENT '审核/驳回意见',
  `submit_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '提交审核时间',
  `audit_time` datetime DEFAULT NULL COMMENT '审核处理时间',
  PRIMARY KEY (`version_id`),
  KEY `idx_expert_id` (`expert_id`),
  KEY `idx_audit_queue` (`audit_status`, `has_avoidance_change`, `submit_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家信息变更与审核版本表';

-- ----------------------------------------------------------------------------
-- 6. 专家回避关系明细表 (n_avoidance)
-- 说明：存储生效版的回避单位与回避人员，支撑毫秒级SQL过滤
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_avoidance`;
CREATE TABLE `n_avoidance` (
  `avoid_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '回避明细ID',
  `expert_id` bigint(20) unsigned NOT NULL COMMENT '专家ID',
  `avoid_type` varchar(16) NOT NULL COMMENT '回避类型: unit-回避单位, person-回避人员',
  `target_name` varchar(128) NOT NULL COMMENT '回避单位全称(已规范化)或被回避人姓名',
  `target_id_card_hash` char(64) NOT NULL DEFAULT '' COMMENT '被回避人身份证哈希(可选，若有则精确匹配)',
  `target_unit` varchar(128) NOT NULL DEFAULT '' COMMENT '被回避人所在单位(无身份证时的联合匹配字段)',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`avoid_id`),
  KEY `idx_expert_id` (`expert_id`),
  KEY `idx_type_target` (`avoid_type`, `target_name`),
  KEY `idx_person_id_hash` (`target_id_card_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家回避关系明细表';

-- ----------------------------------------------------------------------------
-- 7. 专家与标签关联表 (n_expert_tag)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_expert_tag`;
CREATE TABLE `n_expert_tag` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `expert_id` bigint(20) unsigned NOT NULL COMMENT '专家ID',
  `tag_id` bigint(20) unsigned NOT NULL COMMENT '标签ID',
  `operator_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '绑定操作人ID',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '绑定时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_expert_tag` (`expert_id`, `tag_id`),
  KEY `idx_tag_expert` (`tag_id`, `expert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家与标签多对多关联表';

-- ----------------------------------------------------------------------------
-- 8. 考试项目表 (n_project)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_project`;
CREATE TABLE `n_project` (
  `project_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '考试项目ID',
  `project_name` varchar(128) NOT NULL COMMENT '考试项目名称',
  `exam_time` datetime NOT NULL COMMENT '考试时间',
  `exam_type` varchar(64) NOT NULL COMMENT '考试类型(面试/命题/阅卷等)',
  `remark` varchar(500) NOT NULL DEFAULT '' COMMENT '项目备注',
  `creator_id` bigint(20) unsigned NOT NULL COMMENT '创建经办人ID',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`project_id`),
  KEY `idx_exam_time` (`exam_time`),
  KEY `idx_creator` (`creator_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='考试项目表';

-- ----------------------------------------------------------------------------
-- 9. 考前专家抽取任务表 (n_extract_task)
-- 说明：保存条件快照与随机种子，归档后不可删除不可修改
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_extract_task`;
CREATE TABLE `n_extract_task` (
  `task_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '抽取任务ID',
  `receipt_no` varchar(32) NOT NULL DEFAULT '' COMMENT '回执编号(归档时生成: ZJKC-YYYYMMDD-task_id)',
  `project_id` bigint(20) unsigned NOT NULL COMMENT '关联考试项目ID',
  `purpose` varchar(255) NOT NULL DEFAULT '' COMMENT '本次抽取用途说明',
  `filter_snapshot_json` json NOT NULL COMMENT '抽取筛选条件与任务级回避名单快照JSON',
  `high_score_priority` tinyint(1) NOT NULL DEFAULT '0' COMMENT '高分优先开关: 1-开启, 0-关闭',
  `high_score_threshold` decimal(4,1) NOT NULL DEFAULT '90.0' COMMENT '高分优先分数阈值',
  `main_count` int(11) NOT NULL COMMENT '拟抽取主选人数N',
  `backup_count` int(11) NOT NULL DEFAULT '0' COMMENT '拟抽取候补人数M',
  `candidate_pool_size` int(11) NOT NULL DEFAULT '0' COMMENT '过滤后有效候选池总人数',
  `random_seed` varchar(64) NOT NULL DEFAULT '' COMMENT '伪随机算法种子(用于审计100%复算验证)',
  `task_status` varchar(32) NOT NULL DEFAULT 'draft' COMMENT '任务状态: draft-草稿, pending_review-待复核, archived-已归档, notified-已通知, scoring-评分中, completed-已完结',
  `receipt_snapshot_json` json DEFAULT NULL COMMENT '归档时固化的回执单全量快照(含防伪哈希码)',
  `operator_id` bigint(20) unsigned NOT NULL COMMENT '发起经办人ID',
  `extract_time` datetime DEFAULT NULL COMMENT '执行随机抽取时间',
  `archive_time` datetime DEFAULT NULL COMMENT '复核归档锁定时间',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`task_id`),
  KEY `idx_project_id` (`project_id`),
  KEY `idx_operator_status` (`operator_id`, `task_status`),
  KEY `idx_receipt_no` (`receipt_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='考前专家抽取任务表';

-- ----------------------------------------------------------------------------
-- 10. 专家抽取结果明细表 (n_extract_item)
-- 说明：记录主选与候补队列、顺延顶替轨迹及履职联系状态
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_extract_item`;
CREATE TABLE `n_extract_item` (
  `item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '抽取明细ID',
  `task_id` bigint(20) unsigned NOT NULL COMMENT '关联抽取任务ID',
  `project_id` bigint(20) unsigned NOT NULL COMMENT '关联考试项目ID(冗余用于同项目防重抽校验)',
  `expert_id` bigint(20) unsigned NOT NULL COMMENT '专家ID',
  `expert_snapshot_json` json NOT NULL COMMENT '抽取瞬间专家生效版资料快照(姓名/单位/职称/专业)',
  `pool_type` varchar(16) NOT NULL COMMENT '队列类型: main-主选名单, backup-候补名单',
  `draw_batch` int(11) NOT NULL DEFAULT '1' COMMENT '抽取批次(1-首次抽取, >=2-候补耗尽追加补抽)',
  `sort_order` int(11) NOT NULL COMMENT '随机抽取顺序号(决定候补自动顺延次序)',
  `is_active_main` tinyint(1) NOT NULL DEFAULT '0' COMMENT '当前是否有效主选: 1-是(含候补顺延转正), 0-否',
  `is_eliminated` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否已剔除/请假失效: 1-是, 0-否',
  `eliminate_stage` varchar(32) NOT NULL DEFAULT '' COMMENT '失效环节: review-复核人工剔除, duty_leave-履职登记请假',
  `eliminate_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '剔除或请假原因',
  `replaced_by_item_id` bigint(20) unsigned DEFAULT NULL COMMENT '顶替该席位的候补明细ID',
  `duty_status` varchar(32) NOT NULL DEFAULT 'unconfirmed' COMMENT '履职联系状态: unconfirmed-待确认, confirmed-已确认, leave-请假, unreachable-失联',
  `duty_remark` varchar(255) NOT NULL DEFAULT '' COMMENT '联系登记备注',
  `duty_operator_id` bigint(20) unsigned DEFAULT NULL COMMENT '联系结果登记人ID',
  `duty_update_time` datetime DEFAULT NULL COMMENT '联系结果登记时间',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  PRIMARY KEY (`item_id`),
  UNIQUE KEY `uk_project_expert` (`project_id`, `expert_id`),
  KEY `idx_task_pool_order` (`task_id`, `pool_type`, `sort_order`),
  KEY `idx_expert_id` (`expert_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家抽取结果明细表';

-- ----------------------------------------------------------------------------
-- 11. 专家考核评分记录表 (n_score)
-- 说明：一经提交不允许修改删除，驱动综合平均分与连续差评暂停机制
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_score`;
CREATE TABLE `n_score` (
  `score_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '评分记录ID',
  `task_id` bigint(20) unsigned NOT NULL COMMENT '关联抽取任务ID',
  `expert_id` bigint(20) unsigned NOT NULL COMMENT '被评分专家ID',
  `dimension_scores_json` json NOT NULL COMMENT '多维度打分明细JSON([{code, name, weight, score}])',
  `total_score` decimal(4,1) NOT NULL COMMENT '加权折算总分(保留1位小数)',
  `comment` varchar(500) NOT NULL DEFAULT '' COMMENT '文字评语(<=200字)',
  `scorer_id` bigint(20) unsigned NOT NULL COMMENT '评分经办人账号ID',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '评分提交时间(只增不改)',
  PRIMARY KEY (`score_id`),
  UNIQUE KEY `uk_task_expert` (`task_id`, `expert_id`),
  KEY `idx_expert_time` (`expert_id`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='专家考核评分记录表';

-- ----------------------------------------------------------------------------
-- 12. 站内信与短信通知记录表 (n_notice)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_notice`;
CREATE TABLE `n_notice` (
  `notice_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '通知ID',
  `receiver_account_id` bigint(20) unsigned NOT NULL COMMENT '接收人账号ID',
  `channel` varchar(16) NOT NULL COMMENT '通道: site-站内信, sms-短信',
  `biz_type` varchar(32) NOT NULL COMMENT '业务类型: audit_result/extract_selected/profile_remind/auto_suspend',
  `biz_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '关联业务主键ID',
  `title` varchar(128) NOT NULL COMMENT '通知标题',
  `content` varchar(500) NOT NULL COMMENT '通知正文',
  `is_read` tinyint(1) NOT NULL DEFAULT '0' COMMENT '站内信已读状态: 1-已读, 0-未读',
  `send_status` varchar(16) NOT NULL DEFAULT 'pending' COMMENT '发送状态: pending-待发, success-成功, failed-失败',
  `error_msg` varchar(255) NOT NULL DEFAULT '' COMMENT '发送失败原因',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `send_time` datetime DEFAULT NULL COMMENT '实际发送时间',
  PRIMARY KEY (`notice_id`),
  KEY `idx_receiver_read` (`receiver_account_id`, `is_read`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='站内信与短信通知记录表';

-- ----------------------------------------------------------------------------
-- 13. 全量不可篡改操作审计日志表 (n_op_log)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `n_op_log`;
CREATE TABLE `n_op_log` (
  `log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '日志ID',
  `account_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '操作人账号ID(0为系统自动触发)',
  `operator_name` varchar(64) NOT NULL DEFAULT '' COMMENT '操作人姓名快照',
  `role_code` varchar(32) NOT NULL DEFAULT '' COMMENT '操作人角色',
  `module` varchar(32) NOT NULL COMMENT '操作模块: auth/expert/audit/tag/extract/score/system',
  `action` varchar(64) NOT NULL COMMENT '动作标识: register/modify/approve/reject/draw/eliminate/archive/score等',
  `target_type` varchar(32) NOT NULL DEFAULT '' COMMENT '操作对象表/实体类型',
  `target_id` varchar(64) NOT NULL DEFAULT '' COMMENT '操作对象主键值',
  `detail_json` json DEFAULT NULL COMMENT '操作上下文与关键数据快照JSON',
  `client_ip` varchar(45) NOT NULL DEFAULT '' COMMENT '客户端IP',
  `result_status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '执行结果: 1-成功, 0-失败',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '操作时间(只增不改)',
  PRIMARY KEY (`log_id`),
  KEY `idx_module_action_time` (`module`, `action`, `create_time`),
  KEY `idx_account_time` (`account_id`, `create_time`),
  KEY `idx_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='全量操作审计日志表';

-- ============================================================================
-- 初始化基础数据字典与默认超级管理员账号
-- ============================================================================

-- 1. 内置基础标签
INSERT INTO `n_tag` (`tag_name`, `tag_type`, `status`, `sort_order`) VALUES
('命题专家', 'system', 1, 1),
('阅卷专家', 'system', 1, 2),
('面试专家', 'system', 1, 3);

-- 2. 政治面貌字典
INSERT INTO `n_sys_dict` (`dict_type`, `parent_id`, `level`, `dict_code`, `dict_name`, `sort_order`) VALUES
('political', 0, 1, 'cpc_member', '中共党员', 1),
('political', 0, 1, 'cpc_probationary', '中共预备党员', 2),
('political', 0, 1, 'cyl_member', '共青团员', 3),
('political', 0, 1, 'democratic_party', '民主党派', 4),
('political', 0, 1, 'masses', '群众', 5);

-- 3. 学历层次字典
INSERT INTO `n_sys_dict` (`dict_type`, `parent_id`, `level`, `dict_code`, `dict_name`, `sort_order`) VALUES
('education', 0, 1, 'college', '大专', 1),
('education', 0, 1, 'bachelor', '本科', 2),
('education', 0, 1, 'master', '硕士研究生', 3),
('education', 0, 1, 'doctor', '博士研究生', 4);

-- 4. 职称系列字典
INSERT INTO `n_sys_dict` (`dict_type`, `parent_id`, `level`, `dict_code`, `dict_name`, `sort_order`) VALUES
('title', 0, 1, 'none', '无职称', 1),
('title', 0, 1, 'junior', '初级', 2),
('title', 0, 1, 'intermediate', '中级', 3),
('title', 0, 1, 'associate_senior', '副高级', 4),
('title', 0, 1, 'senior', '正高级', 5);

-- 5. 专业分类字典（一期一级大类，预留parent_id多级树）
INSERT INTO `n_sys_dict` (`dict_type`, `parent_id`, `level`, `dict_code`, `dict_name`, `sort_order`) VALUES
('major_category', 0, 1, 'finance_audit', '财会审计类', 1),
('major_category', 0, 1, 'computer_it', '计算机信息技术类', 2),
('major_category', 0, 1, 'engineering', '工程建设类', 3),
('major_category', 0, 1, 'education', '教育类', 4),
('major_category', 0, 1, 'medical_health', '医疗卫生类', 5),
('major_category', 0, 1, 'general_management', '综合管理类', 6);

-- 6. 考试类型字典
INSERT INTO `n_sys_dict` (`dict_type`, `parent_id`, `level`, `dict_code`, `dict_name`, `sort_order`) VALUES
('exam_type', 0, 1, 'interview', '面试', 1),
('exam_type', 0, 1, 'proposition', '命题', 2),
('exam_type', 0, 1, 'marking', '阅卷', 3);

SET FOREIGN_KEY_CHECKS = 1;