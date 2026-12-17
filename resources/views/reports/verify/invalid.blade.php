@extends('reports.verify.layout')
@section('title', 'Link not valid')
@section('content')
    <div class="badge bad">Not valid</div>
    <h1>{{ $message ?? 'This link is not valid.' }}</h1>
    <p>If you scanned a code on a printed report, please contact the laboratory that issued it.</p>
@endsection
