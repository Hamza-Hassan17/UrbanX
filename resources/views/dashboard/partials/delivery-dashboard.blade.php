{{--
    Delivery workspace dashboard (Phase 3 of the admin workspace split).
    Real KPIs from HomeController::deliveryKpis(). Food vs Parcel mirrors
    DeliveryController's queue logic. revenue_today is null (not just
    hidden) for anyone without 'export payroll'.
--}}
<div class="row g-4">
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery.index') }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Orders Today') }}</h6>
                    <h3 class="fw-bold mb-0">{{ $deliveryKpis['orders_today'] }}</h3>
                </div>
            </div>
        </a>
    </div>
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery.index', ['type' => 'food']) }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Food Orders') }}</h6>
                    <h3 class="fw-bold mb-0">{{ $deliveryKpis['food_today'] }}</h3>
                </div>
            </div>
        </a>
    </div>
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery.index', ['type' => 'parcel']) }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Parcel Jobs') }}</h6>
                    <h3 class="fw-bold mb-0">{{ $deliveryKpis['parcel_today'] }}</h3>
                </div>
            </div>
        </a>
    </div>
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery.index', ['status' => 'completed']) }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Completed Today') }}</h6>
                    <h3 class="fw-bold mb-0">{{ $deliveryKpis['completed_today'] }}</h3>
                </div>
            </div>
        </a>
    </div>
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery-riders.index', ['status' => 'available']) }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Riders Online & Available') }}</h6>
                    <h3 class="fw-bold text-success mb-0">{{ $deliveryKpis['riders_available'] }}</h3>
                </div>
            </div>
        </a>
    </div>
    <div class="col-sm-4">
        <a href="{{ route('dashboard.delivery-riders.index', ['online_status' => 'offline']) }}" class="text-decoration-none text-reset d-block">
            <div class="card stats-card border-0 bg-light">
                <div class="card-body">
                    <h6>{{ __('Riders Offline') }}</h6>
                    <h3 class="fw-bold text-secondary mb-0">{{ $deliveryKpis['riders_offline'] ?? 0 }}</h3>
                </div>
            </div>
        </a>
    </div>
    @if ($deliveryKpis['revenue_today'] !== null)
        <div class="col-sm-4">
            <a href="{{ route('dashboard.rider-cash.index') }}" class="text-decoration-none text-reset d-block">
                <div class="card stats-card border-0 bg-light">
                    <div class="card-body">
                        <h6>{{ __('Revenue Today') }}</h6>
                        <h3 class="fw-bold mb-0">{{ \App\Helpers\Helper::formatCurrency($deliveryKpis['revenue_today']) }}</h3>
                    </div>
                </div>
            </a>
        </div>
    @endif
</div>

<div class="row g-4 mt-1">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>{{ __('Orders Trend') }}</h5>
                <small class="text-muted">{{ __('Last 7 Days') }}</small>
            </div>
            <div class="card-body">
                <canvas id="deliveryTrendChart"></canvas>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    new Chart(document.getElementById('deliveryTrendChart').getContext('2d'), {
        type: 'line',
        data: {
            labels: @json($deliveryKpis['trend']->pluck('label')),
            datasets: [{
                label: 'Orders',
                data: @json($deliveryKpis['trend']->pluck('count')),
                fill: true,
                backgroundColor: 'rgba(234,88,12,0.1)',
                borderColor: '#ea580c',
                tension: 0.4,
                pointRadius: 4
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
        }
    });
</script>
