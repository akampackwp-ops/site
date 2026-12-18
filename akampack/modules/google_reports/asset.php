<?php
declare(strict_types=1);
$asset=$_GET['module_asset']??'';
if(!is_string($asset)||!in_array($asset,['style.css','script.js'],true)){http_response_code(404);exit;}
$path=__DIR__.'/'.$asset;if(is_link($path)||!is_file($path)||realpath(dirname($path))!==realpath(__DIR__)){http_response_code(404);exit;}
header($asset==='style.css'?'Content-Type: text/css; charset=utf-8':'Content-Type: application/javascript; charset=utf-8');
header($asset==='script.js'?'Cache-Control: no-store, no-cache, must-revalidate, max-age=0':'Cache-Control: private, max-age=300');readfile($path);
