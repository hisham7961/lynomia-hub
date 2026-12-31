<?php

namespace App\Support\Connect\Shown;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Registry\Connector;
use App\Support\Fabric\Contracts\Covered;

/** لونُ كلمةٍ على شاشة: `ok` و`wn` و`bad`، وفارغٌ حيث لا حكم. ولا يُقال شيءٌ باللون وحده */
final class Tone
{
    public static function ofHealth(string $state): string
    {
        return match ($state) {
            'healthy' => 'ok', 'failing' => 'bad', 'degraded', 'halted' => 'wn', default => '',
        };
    }

    public static function ofAccount(string $state): string
    {
        return match ($state) {
            ConnectAccount::ACTIVE => 'ok', ConnectAccount::NEEDS_AUTHORITY => 'bad', ConnectAccount::PAUSED => 'wn', default => '',
        };
    }

    public static function ofCovered(string $state): string
    {
        return match ($state) {
            Covered::WHOLE => 'ok', Covered::HOLES, Covered::LATE, Covered::PARTIAL, Covered::HALTED => 'wn', default => '',
        };
    }

    public static function ofRun(string $state): string
    {
        return match ($state) {
            ConnectRun::WHOLE => 'ok', ConnectRun::FAILED => 'bad', ConnectRun::PARTIAL, ConnectRun::STOPPED => 'wn', default => '',
        };
    }

    public static function ofStream(string $state): string
    {
        return match ($state) {
            ConnectStream::WELL => 'ok', ConnectStream::STANDS => 'bad', ConnectStream::PARTIAL, ConnectStream::FAILING => 'wn', default => '',
        };
    }

    public static function ofDoor(string $state): string
    {
        return match ($state) {
            ConnectHook::OPEN => 'ok', ConnectHook::WAITS, ConnectHook::PAUSED => 'wn', default => '',
        };
    }

    public static function ofMessage(string $state): string
    {
        return match ($state) {
            ConnectDelivery::DONE => 'ok', ConnectDelivery::SET_ASIDE => 'bad', ConnectDelivery::HELD_BACK => 'wn', default => '',
        };
    }

    /** درجةُ إثبات موصل: ما قرأ حساباً حقيقيّاً وحدَه أخضر */
    public static function ofProof(string $state): string
    {
        return match ($state) {
            Connector::LIVE_VERIFIED => 'ok', Connector::DEGRADED => 'bad', Connector::BLOCKED => 'wn', default => '',
        };
    }
}
