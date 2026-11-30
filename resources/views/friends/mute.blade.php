@extends('layouts.app')
@section('title', $follow->list->name)
@section('robots', 'noindex, nofollow')
@section('content')
<x-mute-card :title="$follow->list->name" :subtitle="__('Emails when :name updates this list', ['name' => $follow->list->creator->name])" :muted="! $follow->notifications" />
@endsection
