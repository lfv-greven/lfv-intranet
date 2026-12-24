<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ExpenseReceiptController;
use App\Livewire\ChatSettingsPage;
use App\Livewire\DepartmentPage;
use App\Livewire\EventPage;
use App\Livewire\ExpensesPage;
use App\Livewire\HomePage;
use App\Livewire\LoginPage;
use App\Livewire\OilLogPage;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::livewire('/auslagen', ExpensesPage::class)->name('expenses');
    Route::get('/auslagen/{expense}/beleg', ExpenseReceiptController::class)->name('expenses.receipt');
    Route::livewire('/chat', ChatSettingsPage::class)->name('chat');
    Route::livewire('/department', DepartmentPage::class)->name('department');
    Route::livewire('/event/{event}', EventPage::class)->name('event');
});

Route::middleware(config('auth.login_required') ? ['auth'] : [])->group(function () {
    Route::livewire('/', HomePage::class);
    Route::livewire('/home', HomePage::class)->name('home');
    Route::livewire('/tanken', 'refueling-page')->name('refueling');
    Route::livewire('/tanken-gespeichert', 'refueling-success-page')->name('refueling.success');
    Route::livewire('/oil', OilLogPage::class)->name('oil');
    Route::livewire('/oil-gespeichert', 'oil-log-success-page')->name('oil.success');
});

Route::livewire('/login', LoginPage::class)->name('login')->middleware('guest');

Route::get('/vf/login', [AuthController::class, 'vfLogin'])->name('auth.vf-login');
Route::any('/vf/iframe', [AuthController::class, 'vfIframe'])->name('auth.vf-iframe');

Route::get('/dl/Teams.pdf', [DepartmentController::class, 'teamDescriptions'])
    ->name('department.descriptions-team');
