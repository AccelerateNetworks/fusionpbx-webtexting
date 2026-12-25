<?php
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";
require_once "resources/header.php";
require_once "resources/paging.php";

if (empty($_SESSION['user']['extension'])) {
	echo "no extensions assigned to user";
	include_once "footer.php";
	die();
}

$targetExtensionUuid = null;
if (!empty($_GET['extension_uuid'])) {
	foreach ($_SESSION['user']['extension'] as $ext) {
		if (($ext['extension_uuid'] ?? '') === $_GET['extension_uuid']) {
			$targetExtensionUuid = $ext['extension_uuid'];
			break;
		}
	}
}
if ($targetExtensionUuid === null && sizeof($_SESSION['user']['extension']) === 1) {
	$targetExtensionUuid = $_SESSION['user']['extension'][0]['extension_uuid'];
}

if ($targetExtensionUuid !== null) {
	$params = ['extension_uuid' => $targetExtensionUuid];
	if (!empty($_GET['group'])) {
		$params['group'] = (string) $_GET['group'];
	} elseif (!empty($_GET['number'])) {
		$params['number'] = (string) $_GET['number'];
	}
	$targetUrl = 'threadlist.php?' . http_build_query($params);
	echo "<script type='text/javascript'>window.location.href = " . json_encode($targetUrl) . ";</script>";
} else {
	echo "<script type='text/javascript'>window.location.href = 'index.php';</script>";
}
