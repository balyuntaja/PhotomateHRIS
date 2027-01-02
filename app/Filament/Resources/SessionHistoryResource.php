<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SessionHistoryResource\Pages;
use App\Livewire\SessionReportAuditCorrection;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Services\BranchBonusService;
use App\Services\SessionAuditCorrectionService;
use App\Services\SessionWorkflowService;
use App\Utils\RupiahHelper;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SessionHistoryResource extends Resource
{
    protected static ?string $model = SessionReport::class;

    protected static ?string $slug = 'session-management/history';

    protected static ?string $navigationGroup = 'Session Management';

    protected static ?string $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'History';

    protected static ?string $modelLabel = 'Riwayat Rekap Sesi';

    protected static ?string $pluralModelLabel = 'Riwayat Rekap Sesi';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        return Auth::check();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query) {
                $query->with(['invoice', 'cabang', 'crews', 'approver']);

                /** @var Karyawan $user */
                $user = Auth::user();
                $workflow = app(SessionWorkflowService::class);

                // Crew only sees own reports; Supervisor/Admin sees all
                if ($user && !$workflow->isSupervisorOrAdmin($user)) {
                    $query->where(function ($q) use ($user) {
                        $q->where('submitted_by', $user->karyawan_id)
                            ->orWhereHas('crews', function ($c) use ($user) {
                                $c->where('karyawan.karyawan_id', $user->karyawan_id);
                            });
                    });
                }
            })
            ->columns([
                Tables\Columns\TextColumn::make('report_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('report_number')
                    ->label('No Rekap')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->color('primary')
                    ->copyable(),

                Tables\Columns\TextColumn::make('crews.nama_lengkap')
                    ->label('Crew')
                    ->badge()
                    ->separator(', ')
                    ->searchable(),

                Tables\Columns\TextColumn::make('cabang.nama_cabang')
                    ->label('Cabang')
                    ->badge()
                    ->color('gray')
                    ->placeholder('-')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('event_note')
                    ->label('Event')
                    ->getStateUsing(fn (SessionReport $record): ?string => $record->supportsEventDetail() ? $record->resolved_event_name : '-')
                    ->description(fn (SessionReport $record): ?string => $record->supportsEventDetail() ? $record->event_date?->translatedFormat('d M Y') : null)
                    ->placeholder('Belum Ada Data Event')
                    ->limit(28)
                    ->tooltip(fn (SessionReport $record): ?string => $record->supportsEventDetail() ? $record->resolved_event_name : null)
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $expressCabangIds = SessionReport::expressEventCabangIds();

                        return $query->whereIn('cabang_id', $expressCabangIds)
                            ->where(function (Builder $q) use ($search) {
                                $q->where('event_note', 'like', "%{$search}%")
                                    ->orWhereHas('invoice', fn (Builder $inv) => $inv->where('event_name', 'like', "%{$search}%"));
                            });
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('total_transactions')
                    ->label('Total Sesi')
                    ->formatStateUsing(fn ($state) => number_format((int) $state, 0, ',', '.') . ' sesi')
                    ->alignCenter()
                    ->badge()
                    ->color('info')
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_sessions')
                    ->label('Total Lembar')
                    ->formatStateUsing(fn ($state) => number_format((int) $state, 0, ',', '.') . ' lembar')
                    ->alignCenter()
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_qris_amount')
                    ->label('Total QRIS')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('total_cash_amount')
                    ->label('Total Tunai')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('grand_total_amount')
                    ->label('Grand Total')
                    ->formatStateUsing(fn ($state, SessionReport $record) => $record->usesManualSessionInput() ? '-' : RupiahHelper::format($state))
                    ->weight('bold')
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('bonus_amount')
                    ->label('Bonus Crew')
                    ->getStateUsing(function (SessionReport $record): string {
                        if (!$record->isNewspaperJanus()) {
                            return '-';
                        }
                        $bonus = (int) $record->bonus_amount;
                        $crewCount = $record->crews->count();
                        if ($bonus > 0) {
                            $perCrew = $crewCount > 0 ? (int) round($bonus / $crewCount) : 0;
                            return RupiahHelper::format($bonus) . ($crewCount > 0 ? ' (@ ' . RupiahHelper::format($perCrew) . ')' : '');
                        }
                        return RupiahHelper::format(0) . ' (Target > 30 sesi)';
                    })
                    ->badge()
                    ->color(function (string $state, SessionReport $record): string {
                        if ($state === '-') {
                            return 'gray';
                        }
                        return (int) $record->bonus_amount >= BranchBonusService::TOTAL_BONUS_AMOUNT ? 'success' : 'warning';
                    })
                    ->alignEnd()
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (SessionReport $record): string => $record->status_color)
                    ->formatStateUsing(fn (SessionReport $record): string => $record->status_label)
                    ->sortable(),

                Tables\Columns\TextColumn::make('approver.nama_lengkap')
                    ->label('Approved By')
                    ->placeholder('-')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('approved_at')
                    ->label('Approved At')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('report_date', 'desc')
            ->filters([
                // 1. Tanggal Filter
                Tables\Filters\Filter::make('tanggal')
                    ->form([
                        Forms\Components\DatePicker::make('dari_tanggal')
                            ->label('Dari Tanggal'),
                        Forms\Components\DatePicker::make('sampai_tanggal')
                            ->label('Sampai Tanggal'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['dari_tanggal'],
                                fn (Builder $query, $date): Builder => $query->whereDate('report_date', '>=', $date),
                            )
                            ->when(
                                $data['sampai_tanggal'],
                                fn (Builder $query, $date): Builder => $query->whereDate('report_date', '<=', $date),
                            );
                    }),

                // 2. Cabang Filter (Newspaper Janus, Express gabungan, Golio)
                Tables\Filters\SelectFilter::make('cabang_id')
                    ->label('Cabang')
                    ->options(fn (): array => SessionReport::historyCabangFilterOptions())
                    ->query(function (Builder $query, array $data): Builder {
                        $cabangIds = SessionReport::resolveHistoryCabangFilterIds($data['value'] ?? null);

                        return $cabangIds === null
                            ? $query
                            : $query->whereIn('cabang_id', $cabangIds);
                    }),

                // 3. Status Filter
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        SessionReport::STATUS_DRAFT => 'Draft',
                        SessionReport::STATUS_WAITING_APPROVAL => 'Waiting Approval',
                        SessionReport::STATUS_REVISION => 'Revision',
                        SessionReport::STATUS_APPROVED => 'Approved',
                    ]),

                // 3. Crew Filter
                Tables\Filters\SelectFilter::make('crew')
                    ->label('Crew')
                    ->options(Karyawan::orderBy('nama_lengkap')->pluck('nama_lengkap', 'karyawan_id'))
                    ->query(function (Builder $query, array $data): Builder {
                        $val = $data['value'] ?? null;
                        return filled($val)
                            ? $query->whereHas('crews', fn ($c) => $c->where('karyawan.karyawan_id', $val))
                            : $query;
                    }),

                // 4. Payment Method Filter
                Tables\Filters\SelectFilter::make('payment_method')
                    ->label('Metode Pembayaran')
                    ->options([
                        'CASH' => 'Tunai',
                        'QRIS' => 'QRIS',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $val = $data['value'] ?? null;
                        return filled($val)
                            ? $query->whereHas('transactions', fn ($t) => $t->where('payment_method', $val))
                            : $query;
                    }),

                // 5. Supervisor Filter
                Tables\Filters\SelectFilter::make('approved_by')
                    ->label('Supervisor (Approver)')
                    ->options(Karyawan::whereIn('role_id', ['R01', 'R06', 'R08', 'R03'])
                        ->orderBy('nama_lengkap')
                        ->pluck('nama_lengkap', 'karyawan_id')),
            ])
            ->actions([
                Tables\Actions\Action::make('detail')
                    ->label('Detail')
                    ->icon('heroicon-o-eye')
                    ->color('secondary')
                    ->modalHeading(fn (SessionReport $record) => 'Detail Riwayat Rekap #' . $record->report_number)
                    ->modalWidth('4xl')
                    ->modalContent(fn (SessionReport $record) => view('filament.resources.session-reports.review-modal', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),

                Tables\Actions\Action::make('edit_koreksi_audit')
                    ->label('Edit Koreksi Audit')
                    ->icon('heroicon-o-pencil-square')
                    ->color('warning')
                    ->authorize('correctAuditTotals')
                    ->visible(fn (SessionReport $record): bool => Gate::allows('correctAuditTotals', $record))
                    ->modalHeading(fn (SessionReport $record): string => 'Edit Koreksi Audit #' . $record->report_number)
                    ->modalDescription('Khusus Admin & Super Admin: koreksi Tanggal Sesi, Total Sesi, dan Total Lembar (serta nominal otomatis per transaksi untuk Newspaper Janus & Express Sharing Profit) disinkronkan secara atomik ke Keuangan, HPP, dan Inventory tanpa duplikasi.')
                    ->modalWidth(fn (SessionReport $record): string => SessionReportAuditCorrection::usesJanusTransactionCorrection($record) ? '5xl' : 'lg')
                    ->modalSubmitActionLabel('Simpan Koreksi')
                    ->fillForm(fn (SessionReport $record): array => SessionReportAuditCorrection::initialFormState($record))
                    ->form(fn (SessionReport $record): array => SessionReportAuditCorrection::formSchema($record))
                    ->action(function (SessionReport $record, array $data, $livewire): void {
                        /** @var Karyawan|null $user */
                        $user = Auth::user();
                        if (! $user instanceof Karyawan) {
                            throw new AuthorizationException('Sesi pengguna tidak valid.');
                        }

                        $payload = SessionReportAuditCorrection::extractSubmissionPayload($record, $data);

                        try {
                            $updated = app(SessionAuditCorrectionService::class)->correctTotals(
                                $record,
                                $user,
                                (int) ($data['new_total_sessions'] ?? 0),
                                $payload['sheets'],
                                (string) ($data['reason'] ?? ''),
                                $payload['transaction_sheets'],
                                $payload['transaction_amounts'],
                                $payload['cash_amount'],
                                $payload['qris_amount'],
                                $payload['deleted_transaction_ids'],
                                $payload['new_report_date'],
                            );

                            Notification::make()
                                ->title('Koreksi audit berhasil disimpan.')
                                ->body(sprintf(
                                    'Rekap %s (%s) diperbarui menjadi %d sesi dan %d lembar.',
                                    $updated->report_number,
                                    $updated->report_date?->translatedFormat('d M Y') ?? '-',
                                    $updated->totalSessionCount(),
                                    $updated->totalSheetCount(),
                                ))
                                ->success()
                                ->send();

                            $livewire->dispatch('session-report-updated');
                        } catch (AuthorizationException $e) {
                            Notification::make()
                                ->title('Akses ditolak')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        } catch (ValidationException $e) {
                            Notification::make()
                                ->title('Data koreksi tidak valid')
                                ->body(collect($e->errors())->flatten()->implode(' '))
                                ->danger()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Gagal menyimpan koreksi audit')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\DeleteAction::make()
                    ->visible(fn () => (bool) Auth::user()?->isSuperAdmin()),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => (bool) Auth::user()?->isSuperAdmin()),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSessionHistories::route('/'),
        ];
    }
}
