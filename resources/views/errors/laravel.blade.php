{{-- Laravel's own minimal error page, for the pages that are not the kitchen board. --}}
@extends('errors::minimal')

@section('title', __($message))
@section('code', $code)
@section('message', __($message))
