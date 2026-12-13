<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

/*
 * Nothing in the suite reaches a real server (MM-31): a request no test faked fails
 * instead of leaving the machine. That has to hold after the shared Slack fakes swap
 * in a fresh Http factory too, which drops whatever the old one was told.
 */

it('refuses a request nobody faked', function () {
    Http::get('https://slack.com/api/auth.test');
})->throws(StrayRequestException::class);

it('still refuses one after the plan post’s Slack fake is set up', function () {
    postPlanSlackAnswers(['ok' => true, 'ts' => '1']);

    Http::get('https://slack.com/api/auth.test');
})->throws(StrayRequestException::class);

it('still refuses one after Slack’s answers in turn are set up', function () {
    slackAnswersInTurn(['ok' => true, 'ts' => '1']);

    Http::get('https://example.com/');
})->throws(StrayRequestException::class);
