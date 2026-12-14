<?php

declare(strict_types=1);

// Standalone simulation. Do not load the Symcon runtime or connect to audio devices.
const KR_READY = 10103;
const IPS_KERNELMESSAGE = 10100;
$level = 10102;
$pollyStatus = 101;
$format = 'mp3';
$rate = '16000';
$reads = 0;

function IPS_GetKernelRunlevel()
{
    return $GLOBALS['level'];
}

function IPS_GetKernelPlatform()
{
    return 'Linux';
}

function Sys_GetNetworkInfo()
{
    return [];
}

function IPS_GetInstanceListByModuleID($id)
{
    return [];
}

function IPS_InstanceExists($id)
{
    return in_array($id, [1, 2, 3], true);
}

function IPS_GetInstance($id)
{
    $types = [1 => Announcement::GUID_POLLY, 2 => Announcement::GUID_SONOS, 3 => Announcement::GUID_MEDIA];
    return ['ModuleInfo' => ['ModuleID' => $types[$id]], 'InstanceStatus' => $id === 1 ? $GLOBALS['pollyStatus'] : 102];
}

function IPS_GetProperty($id, $name)
{
    ++$GLOBALS['reads'];
    if ($id !== 1 || $GLOBALS['level'] !== KR_READY || $GLOBALS['pollyStatus'] !== 102) {
        throw new RuntimeException('Polly interface read before readiness');
    }
    if ($GLOBALS['format'] instanceof Throwable) {
        throw $GLOBALS['format'];
    }
    return $name === 'OutputFormat' ? $GLOBALS['format'] : $GLOBALS['rate'];
}

class IPSModule
{
    public $properties = ['PollyID' => 1, 'OutputType' => 0, 'OutputInstance' => 2];
    public $status = 101;
    public $timer = 0;

    public function __construct($id)
    {
    }

    public function __call($method, $args)
    {
        switch ($method) {
            case 'Create':
            case 'RegisterVariableString':
            case 'RegisterPropertyString':
            case 'RegisterPropertyInteger':
            case 'EnableAction':
            case 'RegisterMessage':
            case 'ApplyChanges':
            case 'MessageSink':
                return;
            case 'RegisterTimer':
                if (strpos($args[2], 'DS_RetryStatus(') !== 0) {
                    throw new RuntimeException('Unexpected timer callback');
                }
                $this->timer = $args[1];
                return;
            case 'SetTimerInterval':
                $this->timer = $args[1];
                return;
            case 'ReadPropertyInteger':
                return $this->properties[$args[0]];
            case 'SetStatus':
                $this->status = $args[0];
                return;
            case 'GetStatus':
                return $this->status;
            case 'Translate':
                return $args[0];
            default:
                throw new RuntimeException('Unexpected output or API call ' . $method);
        }
    }
}

require_once __DIR__ . '/../Announcement/module.php';

function checkState(Announcement $room, int $status, int $timer): void
{
    if ($room->status !== $status || $room->timer !== $timer) {
        throw new RuntimeException("Expected $status/$timer, got $room->status/$room->timer");
    }
}

$rooms = [];
foreach (range(10, 16) as $id) {
    $room = new Announcement($id);
    $room->Create();
    $room->ApplyChanges();
    checkState($room, 206, 1000);
    $room->RetryStatus();
    checkState($room, 206, 1000);
    $rooms[] = $room;
}

$level = KR_READY;
$rooms[0]->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
foreach ($rooms as $room) {
    $room->RetryStatus();
    checkState($room, 206, 5000);
}
ob_start();
$room->Play('Must not be queued');
ob_end_clean();
if ($reads !== 0) {
    throw new RuntimeException('Premature property lookup');
}

$pollyStatus = 102;
foreach ($rooms as $room) {
    $room->RetryStatus();
    checkState($room, 102, 0);
    $before = $reads;
    $room->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
    $room->RetryStatus();
    if ($reads !== $before) {
        throw new RuntimeException('Late notification repeated validation');
    }
}

$format = new RuntimeException('Polly interface unavailable');
$room->ApplyChanges();
checkState($room, 206, 5000);
$format = false;
$room->RetryStatus();
checkState($room, 206, 5000);
$format = 'pcm';
$room->RetryStatus();
checkState($room, 204, 0);
$format = 'mp3';
$rate = false;
$room->ApplyChanges();
checkState($room, 206, 5000);
$rate = '8000';
$room->RetryStatus();
checkState($room, 205, 0);
$rate = '';
$room->ApplyChanges();
checkState($room, 102, 0);
foreach (['OutputInstance' => [0 => 104, 4 => 202, 3 => 203], 'PollyID' => [0 => 104, 4 => 200, 2 => 201]] as $key => $cases) {
    $original = $room->properties[$key];
    foreach ($cases as $value => $expected) {
        $room->properties[$key] = $value;
        $room->ApplyChanges();
        checkState($room, $expected, 0);
    }
    $room->properties[$key] = $original;
}
$room->properties['OutputType'] = Announcement::DS_MEDIA;
$room->properties['OutputInstance'] = 3;
$rate = '8000';
$room->ApplyChanges();
checkState($room, 102, 0);
echo "PASS seven rooms, missing/late ready, delayed Polly, no playback, validation and recovery\n";
