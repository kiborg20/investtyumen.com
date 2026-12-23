<?php
require($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/main/include/prolog_before.php");
require_once $_SERVER["DOCUMENT_ROOT"]."/local/php_interface/include/form_antispam.php";

$iblockID = 47;
$logFile = "callme_b24";

$spamReason = formAntispamValidateCallback($_POST);
if ($spamReason !== null) {
	if (function_exists("l")) {
		l($logFile, ["skip" => $spamReason, "ip" => formAntispamClientIp()]);
	}
	return;
}

if (formAntispamRateLimitHitFile("callme", 3, 3600)) {
	if (function_exists("l")) {
		l($logFile, ["skip" => "rate_limit", "ip" => formAntispamClientIp()]);
	}
	return;
}

$name = trim((string)($_POST["name"] ?? ""));
$phone = trim((string)($_POST["phone"] ?? ""));

if(CModule::IncludeModule("iblock"))
{
    $el = new CIBlockElement;

    $PROPS = array(
        'NAME'=>$name,
        'PHONE'=>$phone,
    );

    $elname = "запрос обратного звонка от ".date("d.m.Y H:i:s");

    $arLoadProductArray = Array(
        "IBLOCK_SECTION_ID" => false,
        "IBLOCK_ID"      => $iblockID,
        "PROPERTY_VALUES"=> $PROPS,
        "NAME"           => $elname,
        "ACTIVE"         => "Y",
    );

    $data = [
        "TITLE" => "Заявка на обратный звонок по телефону - ".$phone,
        "NAME"=>$name,
        "PHONE"=> [
            [ "VALUE"=> $phone, "VALUE_TYPE"=> "WORK" ],
        ],
    ];

     $res = Cinvestments::leadADD($data);

    if($PRODUCT_ID = $el->Add($arLoadProductArray))
        echo $phone;
}
