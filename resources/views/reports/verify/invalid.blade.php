@extends('reports.verify.layout')
@section('title', 'Link not valid / لنک درست نہیں')
@section('content')
    <div class="badge bad">{{ new \Illuminate\Support\HtmlString(\App\Support\Reports\VerifyText::both('not_valid')) }}</div>
    <h1>{{ new \Illuminate\Support\HtmlString(\App\Support\Reports\VerifyText::message($message ?? 'This link is not valid.')) }}</h1>
    <p>{{ new \Illuminate\Support\HtmlString(\App\Support\Reports\VerifyText::both('contact')) }}</p>
@endsection
