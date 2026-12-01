<?php

namespace App\Livewire;

use App\Filament\Forms\Components\EvidenceUpload;
use App\Models\FinancialPaymentMethod;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportCompensationPayment;
use App\Services\SessionCompensationService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

class SessionReportCompensationPanel extends Component implements HasForms
{
    use InteractsWithForms;

    public int $reportId;

    public bool $showPaymentForm = false;

    public ?int $editingPaymentId = null;

    public bool $showAuditLogs = false;

    public ?string $paymentSubmissionToken = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $paymentData = [];

    public function mount(int $reportId): void
    {
        $this->reportId = $reportId;
        $this->paymentForm->fill([]);
    }

    #[On('session-report-updated')]
    public function refreshOnSessionReportUpdated(): void
    {
        // Re-render refreshes event revenue summary when session report or payment totals change.
    }

    protected function getForms(): array
    {
        return [
            'paymentForm',
        ];
    }

    public function paymentForm(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\DatePicker::make('payment_date')
                    ->label('Tanggal Pembayaran')
                    ->default(fn () => now()->toDateString())
                    ->format('Y-m-d')
                    ->displayFormat('d/m/Y')
                    ->native(false)
                    ->required(),

                Forms\Components\TextInput::make('amount')
                    ->label('Nominal Pembayaran')
                    ->rupiah(allowNegative: true)
                    ->required()
                    ->minValue(1)
                    ->placeholder('Contoh: 630.000'),

                Forms\Components\Select::make('payment_method_id')
                    ->label('Metode Pembayaran')
                    ->options(fn (): array => FinancialPaymentMethod::query()
                        ->active()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->required(),

                Forms\Components\TextInput::make('paid_by')
                    ->label('Dibayarkan Oleh')
                    ->placeholder('Nama pihak kedua / penanggung jawab event')
                    ->maxLength(150)
                    ->required(),

                Forms\Components\Select::make('status')
                    ->label('Status Pembayaran')
                    ->options(SessionReportCompensationPayment::STATUS_LABELS)
                    ->default(SessionReportCompensationPayment::STATUS_VALID)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->visible(fn (): bool => $this->editingPaymentId !== null),

                Forms\Components\Textarea::make('void_reason')
                    ->label('Alasan Pembatalan Pembayaran')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('Wajib diisi saat membatalkan pembayaran (histori tetap tersimpan di audit log).')
                    ->visible(fn (Get $get): bool => $this->editingPaymentId !== null && $get('status') === SessionReportCompensationPayment::STATUS_VOID)
                    ->required(fn (Get $get): bool => $this->editingPaymentId !== null && $get('status') === SessionReportCompensationPayment::STATUS_VOID)
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('notes')
                    ->label('Catatan (Opsional)')
                    ->rows(2)
                    ->maxLength(1000)
                    ->placeholder('Opsional, misal: Pelunasan kekurangan omzet sesuai kesepakatan event')
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('correction_reason')
                    ->label('Catatan Koreksi (Audit Log)')
                    ->maxLength(500)
                    ->placeholder('Opsional: Jelaskan alasan koreksi data pembayaran')
                    ->visible(fn (): bool => $this->editingPaymentId !== null)
                    ->columnSpanFull(),

                Forms\Components\Hidden::make('evidence_path'),

                EvidenceUpload::make('evidence_upload')
                    ->label('Bukti Pembayaran (Opsional)')
                    ->directory('session-reports/compensation-evidence')
                    ->storedPath(fn (Get $get): ?string => $get('evidence_path'))
                    ->columnSpanFull(),
            ])
            ->statePath('paymentData')
            ->columns([
                'default' => 1,
                'sm' => 2,
            ]);
    }

    public function openPaymentForm(): void
    {
        $report = SessionReport::with('cabang')->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'recordCompensationPayment', 'Hanya Admin dan Super Admin yang dapat mencatat pembayaran ganti rugi.')) {
            return;
        }

        $this->resetErrorBag();
        $this->editingPaymentId = null;
        $this->paymentSubmissionToken = (string) Str::uuid();

        $defaultMethodId = FinancialPaymentMethod::query()
            ->active()
            ->where('name', 'Transfer')
            ->value('id')
            ?? FinancialPaymentMethod::query()->active()->orderBy('name')->value('id');

        $this->paymentForm->fill([
            'amount' => null,
            'payment_date' => now()->toDateString(),
            'payment_method_id' => $defaultMethodId,
            'paid_by' => null,
            'notes' => null,
            'evidence_path' => null,
            'evidence_upload' => null,
        ]);

        $this->showPaymentForm = true;
    }

    public function openEditPayment(int $paymentId): void
    {
        $report = SessionReport::with('cabang')->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'correctCompensationPayment', 'Hanya Admin dan Super Admin yang dapat mengoreksi pembayaran ganti rugi.')) {
            return;
        }

        $payment = SessionReportCompensationPayment::query()
            ->where('session_report_id', $report->id)
            ->findOrFail($paymentId);

        $this->resetErrorBag();
        $this->editingPaymentId = $payment->id;
        $this->paymentSubmissionToken = null;

        $this->paymentForm->fill([
            'amount' => (int) $payment->amount,
            'payment_date' => $payment->payment_date?->toDateString(),
            'payment_method_id' => $payment->payment_method_id,
            'paid_by' => $payment->paid_by,
            'status' => $payment->status,
            'void_reason' => $payment->void_reason,
            'notes' => $payment->notes,
            'correction_reason' => null,
            'evidence_path' => $payment->evidence_path,
            'evidence_upload' => null,
        ]);

        $this->showPaymentForm = true;
    }

    public function cancelPaymentForm(): void
    {
        $this->resetErrorBag();
        $this->showPaymentForm = false;
        $this->editingPaymentId = null;
        $this->paymentSubmissionToken = null;
        $this->paymentForm->fill([]);
    }

    public function savePayment(): void
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();
        $report = SessionReport::with('cabang')->findOrFail($this->reportId);
        $isCorrection = $this->editingPaymentId !== null;
        $ability = $isCorrection ? 'correctCompensationPayment' : 'recordCompensationPayment';
        $denyMsg = $isCorrection
            ? 'Hanya Admin dan Super Admin yang dapat mengoreksi pembayaran ganti rugi.'
            : 'Hanya Admin dan Super Admin yang dapat mencatat pembayaran ganti rugi.';

        if (! $this->authorizeAction($report, $ability, $denyMsg) || ! $user instanceof Karyawan) {
            return;
        }

        $state = $this->paymentForm->getState();

        $upload = $state['evidence_upload'] ?? null;
        if (filled($upload)) {
            $state['evidence_path'] = is_array($upload) ? reset($upload) : $upload;
        }
        unset($state['evidence_upload']);

        try {
            $service = app(SessionCompensationService::class);

            if ($isCorrection) {
                $payment = SessionReportCompensationPayment::query()
                    ->where('session_report_id', $report->id)
                    ->findOrFail($this->editingPaymentId);

                $service->correctPayment($payment, $user, $state);
                $title = 'Koreksi pembayaran ganti rugi berhasil disimpan.';
            } else {
                $state['idempotency_key'] = $this->paymentSubmissionToken;
                $service->recordPayment($report, $user, $state);
                $title = 'Pembayaran ganti rugi berhasil ditambahkan ke pendapatan event.';
            }

            $this->cancelPaymentForm();

            Notification::make()
                ->title($title)
                ->success()
                ->send();

            $this->dispatch('session-report-updated');
            $this->dispatch('$refresh');
        } catch (ValidationException $e) {
            throw $this->prefixValidationException($e, 'paymentData');
        } catch (AuthorizationException $e) {
            Notification::make()
                ->title('Akses ditolak')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal menyimpan pembayaran ganti rugi')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function toggleAuditLogs(): void
    {
        $this->showAuditLogs = ! $this->showAuditLogs;
    }

    protected function authorizeAction(SessionReport $report, string $ability, string $message): bool
    {
        if (! $report->isExpressSharingProfit()) {
            $this->showPaymentForm = false;

            Notification::make()
                ->title('Fitur tidak tersedia')
                ->body('Pembayaran Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.')
                ->danger()
                ->send();

            return false;
        }

        $user = Auth::user();
        if (! $user instanceof Karyawan || ! Gate::forUser($user)->allows($ability, $report)) {
            $this->showPaymentForm = false;

            Notification::make()
                ->title('Akses ditolak')
                ->body($message)
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    protected function prefixValidationException(ValidationException $exception, string $prefix): ValidationException
    {
        $mapped = [];
        foreach ($exception->errors() as $key => $messages) {
            $targetKey = str_starts_with($key, $prefix . '.') ? $key : $prefix . '.' . $key;
            $mapped[$targetKey] = $messages;
        }

        return ValidationException::withMessages($mapped);
    }

    public function render()
    {
        $report = SessionReport::with([
            'cabang',
            'transactions',
            'compensationPayments.recorder',
            'compensationPayments.updater',
            'compensationPayments.paymentMethod',
            'compensationAuditLogs.user',
        ])->find($this->reportId);

        /** @var Karyawan|null $user */
        $user = Auth::user();
        $isExpressSharingProfit = $report?->isExpressSharingProfit() ?? false;
        $canView = $isExpressSharingProfit
            && $report instanceof SessionReport
            && $user instanceof Karyawan
            && Gate::forUser($user)->allows('viewCompensation', $report);

        $canRecordPayment = $canView && Gate::forUser($user)->allows('recordCompensationPayment', $report);
        $canCorrectPayment = $canView && Gate::forUser($user)->allows('correctCompensationPayment', $report);

        $summary = ($canView && $report)
            ? app(SessionCompensationService::class)->eventRevenueSummary($report)
            : null;

        $payments = $report?->compensationPayments ?? collect();
        $auditLogs = $report?->compensationAuditLogs ?? collect();

        return view('livewire.session-report-compensation-panel', [
            'report' => $report,
            'visible' => $canView,
            'canRecordPayment' => $canRecordPayment,
            'canCorrectPayment' => $canCorrectPayment,
            'summary' => $summary,
            'payments' => $payments,
            'auditLogs' => $auditLogs,
        ]);
    }
}
