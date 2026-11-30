@extends('layouts.app')
@section('title', $alert->before['list_name'] ?? $alert->before['owner'])
@section('robots', 'noindex, nofollow')
@section('content')
<x-mute-card :title="$alert->before['list_name'] ?? $alert->before['owner']" :subtitle="__('Emails about gifts you reserved')" :muted="$alert->muted_at !== null" />
@endsection
