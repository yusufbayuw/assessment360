@extends('reviewer.layout', ['portalGuard' => 'employee_portal'])
@section('title', 'Hasil Saya')
@section('content')
    <section class="portal-card employee-portal-card" aria-labelledby="results-heading">
        <h1 id="results-heading">Hasil Saya</h1>
        <p class="login-description">Hanya hasil Anda sendiri yang telah dipublikasikan dan dapat diakses melalui portal ini.</p>
        @foreach($results as $result)
            <section class="portal-field" aria-label="{{ $result->period->name }}">
                <h2>{{ $result->period->name }}</h2>
                <p>{{ \App\Services\Assessment\EmployeePortal::status($result) }}</p>
                <a class="button button-primary" href="{{ route('employee-portal.result', $result) }}">Lihat hasil · {{ $result->period->name }}</a>
            </section>
        @endforeach
        {{ $results->links() }}
    </section>
@endsection
