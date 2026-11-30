@extends('layouts.app')
@php($group = str_replace("\u{2014}", '·', $participant->exchange->name))
@section('title', $group)
@section('robots', 'noindex, nofollow')
@section('content')
<x-mute-card :title="$group" :subtitle="__('Draw reminders by email')" :muted="$participant->reminders_muted_at !== null" />
@endsection
