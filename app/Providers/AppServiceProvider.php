<?php

namespace App\Providers;

use App\Order;
use App\Plate;
use App\Policies\OrderPolicy;
use App\Policies\PlatePolicy;
use App\Policies\PromotionPolicy;
use App\Promotion;
use App\Policies\RestaurantPolicy;
use App\Policies\UserPolicy;
use App\Restaurant;
use App\User;
use Illuminate\Support\Facades\Gate;

use App\I18n\StringsLoader;
use App\Payments\BraintreeGateway;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Agent\Llm\AnthropicClient;
use App\Agent\Llm\LlmClient;
use App\Agent\Sql\Actor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // counts the rows of every SELECT for the SQL history of the assistant (no change of behaviour)
        \App\Agent\Trace\TracedConnections::register();

        // the payment driver is a deploy choice (PAYMENT_DRIVER), the order flow never changes
        $this->app->singleton(PaymentGateway::class, fn () => match (config('services.payments.driver')) {
            'braintree' => BraintreeGateway::fromConfig(config('services.braintree')),
            'fake' => new FakeGateway(),
            default => throw new \InvalidArgumentException('Unknown PAYMENT_DRIVER: ' . config('services.payments.driver')),
        });

        // the model behind the AI assistant is a deploy choice (AGENT_LLM_DRIVER); tests bind a scripted one
        $this->app->bind(LlmClient::class, fn () => match (config('agent.llm.driver')) {
            'anthropic' => new AnthropicClient,
            'openai' => new \App\Agent\Llm\OpenAiClient,
            default => throw new \InvalidArgumentException('Unknown AGENT_LLM_DRIVER: '.config('agent.llm.driver')),
        });

        // every translation (__(), validation, mail) comes from resources/js/utils/strings.json
        $this->app->extend('translation.loader', fn ($files) => new StringsLoader($files));
    }

    public function boot(): void
    {
        // AI assistant: answers per hour by level; a guest or a shared demo account counts per IP, an account per id (own counter)
        RateLimiter::for('assistant', function (Request $request) {
            $user = $request->user();
            $actor = Actor::forUser($user);
            $perHour = (int) config("agent.quota.per_hour.{$actor->level}", 10);
            $key = ($actor->userId !== null && ! $user->isDemoAccount()) ? 'user:'.$actor->userId : 'ip:'.$request->ip();

            return Limit::perHour($perHour)->by('assistant:'.$key);
        });

        // pagination markup of the Foodsy design system (resources/views/pagination/foodsy.blade.php)
        Paginator::defaultView('pagination.foodsy');
        Paginator::defaultSimpleView('pagination.foodsy');

        // ownership rules of the partner hub (SEC-1..SEC-4)
        Gate::policy(Restaurant::class, RestaurantPolicy::class);
        Gate::policy(Plate::class, PlatePolicy::class);
        Gate::policy(Promotion::class, PromotionPolicy::class);
        // AI assistant conversations: only the account that owns them
        Gate::policy(\App\AgentConversation::class, \App\Policies\ConversationPolicy::class);
        // reviews: only the customer of a delivered order, within the review window
        Gate::policy(Order::class, OrderPolicy::class);
        // platform backoffice (/platform): one admin role, account actions through UserPolicy
        Gate::policy(User::class, UserPolicy::class);
        Gate::define('platform', fn (User $user) => $user->isAdmin() && ! $user->isBanned());
    }
}
