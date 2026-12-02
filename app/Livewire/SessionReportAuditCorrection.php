<?php

namespace App\Livewire;

use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Services\SessionAuditCorrectionService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class SessionReportAuditCorrection extends Component implements HasForms
{
    use InteractsWithForms;

    public int $reportId;

    public bool $isEditing = false;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(int $reportId): void
    {
        $this->reportId = $reportId;
        $this->fillFormFromReport();
    }

    #[On('session-report-updated')]
    public function refreshCorrectionHistory(): void
    {
        $this->fillFormFromReport();
    }

    public static function formSchema(): array
    {
        return [
            Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 3,
            ])
                ->schema([
                    Forms\Components\TextInput::make('report_number')
                        ->label('Nomor Rekap Sesi')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\TextInput::make('report_date_display')
                        ->label('Tanggal Rekap')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\TextInput::make('cabang_name_display')
                        ->label('Cabang')
                        ->disabled()
                        ->dehydrated(false),
                ]),

            Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 2,
            ])
                ->schema([
                    Forms\Components\TextInput::make('current_total_sessions')
                        ->label('Total Sesi Saat Ini')
                        ->disabled()
                        ->dehydrated(false),

                    Forms\Components\TextInput::make('current_total_sheets')
                        ->label('Total Lembar Saat Ini')
                        ->disabled()
                        ->dehydrated(false),
                ]),

            Forms\Components\Grid::make([
                'default' => 1,
                'sm' => 2,
            ])
                ->schema([
                    Forms\Components\TextInput::make('new_total_sessions')
                        ->label('Total Sesi Setelah Koreksi')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required()
                        ->rules(['required', 'integer', 'min:0']),

                    Forms\Components\TextInput::make('new_total_sheets')
                        ->label('Total Lembar Setelah Koreksi')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required()
                        ->rules(['required', 'integer', 'min:0']),
                ]),

            Forms\Components\Textarea::make('reason')
                ->label('Alasan Koreksi')
                ->placeholder('Tuliskan alasan hasil audit operasional (wajib diisi)...')
                ->rows(2)
                ->required()
                ->maxLength(1000)
                ->rules(['required', 'string', 'max:1000'])
                ->columnSpanFull(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function initialFormState(?SessionReport $report): array
    {
        $currentSessions = $report ? $report->totalSessionCount() : 0;
        $currentSheets = $report ? $report->totalSheetCount() : 0;

        return [
            'report_number' => $report?->report_number ?? '-',
            'report_date_display' => $report?->report_date ? $report->report_date->translatedFormat('d F Y') : '-',
            'cabang_name_display' => $report?->cabang?->nama_cabang ?? '-',
            'current_total_sessions' => $currentSessions,
            'current_total_sheets' => $currentSheets,
            'new_total_sessions' => $currentSessions,
            'new_total_sheets' => $currentSheets,
            'reason' => '',
        ];
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema(static::formSchema())
            ->statePath('data');
    }

    public function openEdit(): void
    {
        $report = SessionReport::with(['cabang'])->findOrFail($this->reportId);

        if (! $this->authorizeAuditCorrection($report, 'Hanya Admin atau Super Admin yang dapat melakukan koreksi audit total sesi dan lembar.')) {
            return;
        }

        $this->resetErrorBag();
        $this->fillFormFromReport($report);
        $this->isEditing = true;
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->fillFormFromReport();
        $this->isEditing = false;
    }

    public function save(): void
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();
        $report = SessionReport::with(['cabang'])->findOrFail($this->reportId);

        if (! $user instanceof Karyawan || ! $this->authorizeAuditCorrection($report, 'Hanya Admin atau Super Admin yang dapat menyimpan koreksi audit total sesi dan lembar.')) {
            return;
        }

        $state = $this->form->getState();

        try {
            $updated = app(SessionAuditCorrectionService::class)->correctTotals(
                $report,
                $user,
                (int) ($state['new_total_sessions'] ?? 0),
                (int) ($state['new_total_sheets'] ?? 0),
                (string) ($state['reason'] ?? ''),
            );

            $this->isEditing = false;
            $this->fillFormFromReport($updated);

            Notification::make()
                ->title('Koreksi audit berhasil disimpan.')
                ->body(sprintf(
                    'Rekap %s diperbarui menjadi %d sesi dan %d lembar.',
                    $updated->report_number,
                    $updated->totalSessionCount(),
                    $updated->totalSheetCount(),
                ))
                ->success()
                ->send();

            $this->dispatch('$refresh');
            $this->dispatch('session-report-updated');
        } catch (AuthorizationException $e) {
            $this->isEditing = false;

            Notification::make()
                ->title('Akses ditolak')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('data.' . $field, implode(' ', $messages));
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal menyimpan koreksi audit.')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function authorizeAuditCorrection(SessionReport $report, string $deniedMessage): bool
    {
        $user = Auth::user();

        if (! $user instanceof Karyawan || Gate::forUser($user)->denies('correctAuditTotals', $report)) {
            $this->isEditing = false;

            Notification::make()
                ->title('Akses ditolak')
                ->body($deniedMessage)
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    protected function fillFormFromReport(?SessionReport $report = null): void
    {
        $report ??= SessionReport::with(['cabang'])->find($this->reportId);

        $this->form->fill(static::initialFormState($report));
    }

    public function render()
    {
        $report = SessionReport::with(['cabang', 'auditCorrections.corrector'])->find($this->reportId);
        $user = Auth::user();
        $canCorrect = $report && $user instanceof Karyawan && Gate::forUser($user)->allows('correctAuditTotals', $report);

        return view('livewire.session-report-audit-correction', [
            'report' => $report,
            'canCorrect' => $canCorrect,
            'corrections' => $report?->auditCorrections ?? collect(),
        ]);
    }
}
