<?php

namespace App\Filament\Resources\Expenses;

use App\Enums\ExpenseStatus;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Jobs\EnrichExpenseWithIban;
use App\Models\Expense;
use App\Rules\ReadableReceipt;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'Auslagen';

    protected static string|\UnitEnum|null $navigationGroup = 'Finanzen';

    protected static ?string $label = 'Auslagen';

    protected static ?string $pluralLabel = 'Auslagen';

    public static function getNavigationBadge(): ?string
    {
        return Expense::open()->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Expense::open()->count() > 0 ? 'info' : 'gray';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('reason')
                    ->required()
                    ->label('Wofür war der Einkauf?'),
                Select::make('user_id')
                    ->label('Mitglied')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->relationship('user', modifyQueryUsing: fn ($query) => $query->orderBy('lastname')->orderBy('firstname'))
                    ->getOptionLabelFromRecordUsing(fn ($record) => sprintf('%s %s', $record->firstname, $record->lastname)),
                FileUpload::make('receipt_filename')
                    ->acceptedFileTypes(Expense::RECEIPT_MIME_TYPES)
                    ->rule(new ReadableReceipt)
                    ->required()
                    ->directory('expenses')
                    ->label('Belege')
                    ->moveFiles()
                    ->disk(config('filesystems.default'))
                    ->previewable(false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->poll('5s')
            ->stackedOnMobile()
            ->extraAttributes(['class' => '@container/expenses'])
            ->columns([
                TextColumn::make('id')
                    ->copyable()
                    ->hidden(app()->isProduction()),
                TextColumn::make('created_at')
                    ->sortable()
                    ->label('Erstellt')
                    ->date('d.m.Y'),
                TextColumn::make('user.name')
                    ->wrap()
                    ->extraAttributes(['class' => 'wrap-anywhere'])
                    ->label('Von'),
                TextColumn::make('reason')
                    ->wrap()
                    ->extraAttributes(['class' => 'wrap-anywhere'])
                    ->label('Für'),
                TextColumn::make('iban')
                    ->label('IBAN')
                    ->copyable()
                    ->copyMessage('Kopiert')
                    ->formatStateUsing(fn ($state) => iban_to_obfuscated_format($state)),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (Expense $record) => match ($record->status) {
                        ExpenseStatus::OPEN => 'warning',
                        ExpenseStatus::PROCESSING => 'info',
                        ExpenseStatus::VERIFY_DELIVERY => $record->canReviewDelivery() ? 'warning' : 'info',
                        ExpenseStatus::FAILED => 'danger',
                        ExpenseStatus::APPROVED => 'success',
                        ExpenseStatus::REJECTED => 'gray',
                    })
                    ->formatStateUsing(fn (Expense $record) => $record->status === ExpenseStatus::VERIFY_DELIVERY && ! $record->canReviewDelivery()
                        ? 'Im Versand' : $record->status->getLabel())
                    ->tooltip(fn (Expense $record) => $record->status === ExpenseStatus::FAILED
                        ? 'Kein Versand. Beleg prüfen und ggf. erneut freigeben. Signierte oder geschützte PDFs separat bearbeiten.'
                        : null),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Freigeben')
                    ->requiresConfirmation()
                    ->modalDescription('Den Beleg an die Buchhaltung senden und anschließend das Mitglied benachrichtigen?')
                    ->visible(fn (Expense $record) => $record->canApprove())
                    ->action(fn (Expense $record) => rescue(
                        fn () => $record->queueApproval(),
                        fn () => Notification::make()->danger()->title('Freigabe konnte nicht gestartet werden. Bitte erneut versuchen.')->send(),
                    )),
                Action::make('confirm_delivery')
                    ->label('Eingang bestätigt')
                    ->visible(fn (Expense $record) => $record->canReviewDelivery())
                    ->requiresConfirmation()
                    ->modalDescription('Die Buchhaltung hat den Eingang bestätigt. Nur das Mitglied wird benachrichtigt.')
                    ->action(fn (Expense $record) => rescue(
                        fn () => $record->confirmDelivery(),
                        fn () => Notification::make()->danger()->title('Eingang konnte nicht gespeichert werden. Bitte erneut bestätigen.')->send(),
                    )),
                Action::make('reopen')
                    ->label('Wieder öffnen')
                    ->visible(fn (Expense $record) => $record->status === ExpenseStatus::REJECTED || $record->canReviewDelivery())
                    ->requiresConfirmation()
                    ->modalDescription(fn (Expense $record) => $record->canReviewDelivery()
                        ? 'Nur wieder öffnen, wenn die Buchhaltung bestätigt hat, dass der Beleg fehlt. Danach ist eine neue Freigabe möglich.'
                        : 'Die Auslage wieder auf „Offen“ setzen?')
                    ->action(fn (Expense $record) => Expense::whereKey($record->id)
                        ->where('status', $record->status)->where('updated_at', $record->updated_at)
                        ->update(['status' => ExpenseStatus::OPEN])),
                Action::make('reject')
                    ->label('Verwerfen')
                    ->color('danger')
                    ->iconButton()
                    ->icon('heroicon-o-trash')
                    ->visible(fn (Expense $record) => in_array($record->status, [ExpenseStatus::OPEN, ExpenseStatus::FAILED], true))
                    ->requiresConfirmation()
                    ->modalDescription('Die tägliche Bereinigung löscht verworfene Auslagen einschließlich des Belegs.')
                    ->action(fn (Expense $record) => Expense::whereKey($record->id)
                        ->where('status', $record->status)->update(['status' => ExpenseStatus::REJECTED])),
                Action::make('reload_iban')
                    ->tooltip('IBAN neu aus dem Vereinsflieger auslesen')
                    ->color('gray')
                    ->iconButton()
                    ->icon('heroicon-o-arrow-path')
                    ->hidden(fn ($record) => $record->status != ExpenseStatus::OPEN)
                    ->action(function ($record) {
                        EnrichExpenseWithIban::dispatch($record);

                        Notification::make()
                            ->title('Einen Augenblick...')
                            ->body('Die IBAN wird in den nächsten Sekunden automatisch aktualisiert.')
                            ->success()
                            ->send();
                    }),
                Action::make('show_receipt')
                    ->label('Beleg ansehen')
                    ->color('gray')
                    ->iconButton()
                    ->icon('heroicon-s-eye')
                    ->url(fn (Expense $record) => route('expenses.receipt', $record), shouldOpenInNewTab: true),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageExpenses::route('/'),
        ];
    }
}
