<?php

use Tianyage\SimpleCache\Cache;

require_once '../vendor/autoload.php';

$testdb = 9;

function root_path()
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR;
}

try {
    $redis0 = Cache::getInstance(0, 'default');
    $redis1 = Cache::getInstance(1, 'default');
    $redis2 = Cache::getInstance(2, 'default');
    $redis3 = Cache::getInstance(3, 'default');
    
    $redis0->setex('testfff00', 20, date("Y-m-d H:i:s") . '这是0');
    echo $redis0->get('testfff00') . PHP_EOL;
    
    $redis1->setex('testfff11', 20, date("Y-m-d H:i:s") . '这是1');
    echo $redis1->get('testfff11') . PHP_EOL;
    
    $redis2->setex('testfff22', 20, date("Y-m-d H:i:s") . '这是2');
    echo $redis2->get('testfff22') . PHP_EOL;
    
    $redis3->setex('testfff33', 20, date("Y-m-d H:i:s") . '这是3');
    echo $redis3->get('testfff33') . PHP_EOL;
} catch (Exception $e) {
    echo $e->getMessage();
    die;
}


print_r(Cache::queryInstance());

//$arr = Cache::redisScan('test*', $testdb);
//print_r($arr);
//
//var_dump(Cache::delMutil('test*', $testdb));