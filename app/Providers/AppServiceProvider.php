<?php

namespace App\Providers;

use App\Events\DispatchDashboardChanged;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\RideLocationPing;
use App\Models\StaleJobAlert;
use App\Models\User;
use App\Rules\MaxUploadSize;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([Ride::class, RestaurantOrder::class, StaleJobAlert::class] as $model) {
            $model::saved(fn () => DispatchDashboardChanged::publish('jobs'));
            $model::deleted(fn () => DispatchDashboardChanged::publish('jobs'));
        }

        RideLocationPing::created(fn () => DispatchDashboardChanged::publish('location'));
        User::updated(function (User $user) {
            if ($user->wasChanged(['online_status', 'driver_status'])) {
                DispatchDashboardChanged::publish('presence');
            } elseif ($user->wasChanged(['lat', 'lang'])) {
                DispatchDashboardChanged::publish('location');
            }
        });

        Validator::extend('max_size', function ($attribute, $value, $parameters, $validator) {
            $rule = new MaxUploadSize();
            $fail = function ($message) use ($validator, $attribute) {
                $validator->errors()->add($attribute, $message);
            };
            $rule->validate($attribute, $value, $fail);
            return !$validator->errors()->has($attribute);
        });
    }
}
