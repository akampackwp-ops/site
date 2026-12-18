<?php
declare(strict_types=1);
$asset=$_GET['module_asset']??'';$allowed=['style.css'=>'text/css; charset=utf-8','script.js'=>'application/javascript; charset=utf-8'];
if(!is_string($asset)||!isset($allowed[$asset])){http_response_code(404);exit;}
$path=__DIR__.DIRECTORY_SEPARATOR.$asset;
if(is_link($path)||!is_file($path)||realpath(dirname($path))!==realpath(__DIR__)){http_response_code(404);exit;}
header('Content-Type: '.$allowed[$asset]);header('Cache-Control: private, max-age=300');header('X-Content-Type-Options: nosniff');readfile($path);
