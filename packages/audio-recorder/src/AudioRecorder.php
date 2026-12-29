<?php

declare(strict_types=1);

namespace Surface\AudioRecorder;

use Surface\Native;
use Surface\NativeRequest;

final class AudioRecorder
{
    public static function status(): NativeRequest
    {
        return Native::request('audio_recorder', 'status');
    }

    public static function requestPermission(): NativeRequest
    {
        return Native::request('audio_recorder', 'permission');
    }

    public static function start(): NativeRequest
    {
        return Native::request('audio_recorder', 'start');
    }

    public static function pause(): NativeRequest
    {
        return Native::request('audio_recorder', 'pause');
    }

    public static function resume(): NativeRequest
    {
        return Native::request('audio_recorder', 'resume');
    }

    /** Resolves to the path of a new M4A in the app's data directory. */
    public static function stop(): NativeRequest
    {
        return Native::request('audio_recorder', 'stop');
    }

    public static function cancel(): NativeRequest
    {
        return Native::request('audio_recorder', 'cancel');
    }
}
