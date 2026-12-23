<?php

// Includes
	require_once dirname(__DIR__, 4) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once dirname(__DIR__, 2) . "/src/DashboardHelper.php";

// Execute inside an isolated closure so local variables never leak into core/dashboard/index.php
	echo (static function (
		$db,
		$settingsObj,
		string $domainUuid,
		string $projectPath,
		$widgetName,
		$widgetIcon,
		$widgetChartType,
		$widgetDetailsState,
		$widgetNumberBg,
		$widgetNumberFg
	): string {
		$hasError = false;
		$smsExtensions = [];
		$totalUnread = 0;

		try {
			if (!is_object($db)) {
				$db = new database;
			}

			$assigned = DashboardHelper::assignedExtensions($_SESSION['user']['extension'] ?? null);

			$destinations = [];
			if (!empty($assigned) && $domainUuid !== '') {
				$sql = "SELECT d.extension_uuid, d.phone_number, COALESCE(e.description, '') AS description
						FROM webtexting_destinations d
						LEFT JOIN v_extensions e
						  ON e.domain_uuid = d.domain_uuid
						 AND e.extension_uuid = d.extension_uuid
						WHERE d.domain_uuid = :domain_uuid";
				$rows = $db->select($sql, ['domain_uuid' => $domainUuid], 'all');
				if ($rows === false) {
					$hasError = true;
					$errMsg = is_array($db->message ?? null) ? ($db->message['message'] ?? 'unknown database error') : 'unknown database error';
					error_log("webtexting dashboard destinations query failed: {$errMsg}");
				} elseif (is_array($rows)) {
					foreach ($rows as $row) {
						if (!empty($row['extension_uuid'])) {
							$destinations[$row['extension_uuid']] = $row;
						}
					}
				}
			}

			$unreadSql = DashboardHelper::buildUnreadCountSql();
			foreach ($assigned as $ext) {
				$extUuid = $ext['extension_uuid'];
				if (!isset($destinations[$extUuid])) {
					continue;
				}
				$dest = $destinations[$extUuid];
				$rawPhone = (string)($dest['phone_number'] ?? '');
				$localNumber = DashboardHelper::normalizeDestinationNumber($rawPhone);
				$unread = 0;
				$extUnreadError = false;

				if ($localNumber !== '' && $domainUuid !== '') {
					$countRow = $db->select($unreadSql, [
						'domain_uuid' => $domainUuid,
						'extension_uuid' => $extUuid,
						'local_number' => $localNumber,
					], 'row');
					if ($countRow === false) {
						$hasError = true;
						$extUnreadError = true;
						$errMsg = is_array($db->message ?? null) ? ($db->message['message'] ?? 'unknown database error') : 'unknown database error';
						error_log("webtexting dashboard unread count failed for ext {$extUuid}: {$errMsg}");
					} elseif (is_array($countRow) && isset($countRow['unread_count'])) {
						$unread = max(0, (int)$countRow['unread_count']);
					}
				}

				$totalUnread += $unread;
				$desc = trim((string)($dest['description'] ?? ''));
				if ($desc === '') {
					$desc = trim($ext['description']);
				}
				$smsExtensions[] = [
					'extension_uuid' => $extUuid,
					'user' => $ext['user'],
					'phone_display' => DashboardHelper::formatPhoneDisplay($rawPhone),
					'description' => $desc !== '' ? $desc : 'N/A',
					'unread' => $extUnreadError ? null : $unread,
					'unread_error' => $extUnreadError,
					'url' => rtrim($projectPath, '/') . '/app/webtexting/threadlist.php?extension_uuid=' . rawurlencode($extUuid),
				];
			}
		} catch (\Throwable $e) {
			$hasError = true;
			error_log("webtexting dashboard unexpected error: " . $e->getMessage());
		}

		$primaryUrl = DashboardHelper::primaryTargetUrl($projectPath, $smsExtensions);
		$hasSettings = is_object($settingsObj) && method_exists($settingsObj, 'get');

		return DashboardHelper::renderWidget([
			'label' => !empty($widgetName) ? (string)$widgetName : 'Web Texting',
			'icon' => !empty($widgetIcon) ? (string)$widgetIcon : 'fa-solid fa-comments',
			'chart_type' => !empty($widgetChartType) ? (string)$widgetChartType : 'icon',
			'details_state' => !empty($widgetDetailsState) ? (string)$widgetDetailsState : 'hidden',
			'number_background_color' => $widgetNumberBg,
			'number_text_color' => $widgetNumberFg,
			'primary_url' => $primaryUrl,
			'total_unread' => $totalUnread,
			'has_error' => $hasError,
			'extensions' => $smsExtensions,
			'chart_main_color' => $hasSettings ? ($settingsObj->get('theme', 'dashboard_missed_calls_chart_main_color') ?? '#0292ff') : '#0292ff',
			'chart_sub_color' => $hasSettings ? ($settingsObj->get('theme', 'dashboard_missed_calls_chart_sub_color') ?? '#d4d4d4') : '#d4d4d4',
			'chart_border_color' => $hasSettings ? ($settingsObj->get('theme', 'dashboard_chart_border_color') ?? '') : '',
			'chart_border_width' => $hasSettings ? ($settingsObj->get('theme', 'dashboard_chart_border_width') ?? '0') : '0',
		]);
	})(
		$database ?? null,
		$settings ?? null,
		(string)($_SESSION['domain_uuid'] ?? ($domain_uuid ?? '')),
		defined('PROJECT_PATH') ? (string)PROJECT_PATH : '',
		$widget_name ?? null,
		$widget_icon ?? null,
		$widget_chart_type ?? null,
		$widget_details_state ?? null,
		$widget_number_background_color ?? null,
		$widget_number_text_color ?? null
	);
?>
