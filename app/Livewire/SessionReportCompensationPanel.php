<?php

namespace App\Livewire;

use App\Filament\Forms\Components\EvidenceUpload;
use App\Models\FinancialPaymentMethod;
use App\Models\Karyawan;
use App\Models\SessionReport;
use App\Models\SessionReportCompensation;
use App\Models\SessionReportCompensationPayment;
use App\Services\SessionCompensationService;
use App\Utils\RupiahHelper;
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

    public bool $showAgreementForm = false;

    public bool $showPaymentForm = false;

    public ?int $editingPaymentId = null;

    public bool $showAuditLogs = false;

    public ?string $paymentSubmissionToken = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $agreementData = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $paymentData = [];

    public function mount(int $reportId): void
    {
        $this->reportId = $reportId;
        $this->fillAgreementForm();
        $this->paymentForm->fill([]);
    }

    #[On('session-report-updated')]
    public function refreshOnSessionReportUpdated(): void
    {
        // Re-render refreshes evaluation summary when session report totals change.
    }

    protected function getForms(): array
    {
        return [
            'agreementForm',
            'paymentForm',
        ];
    }

    public function agreementForm(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Radio::make('obligation_status')
                    ->label('Status Kewajiban')
                    ->options(SessionReportCompensation::OBLIGATION_LABELS)
                    ->default(SessionReportCompensation::OBLIGATION_NONE)
                    ->inline()
                    ->inlineLabel(false)
                    ->live()
                    ->required()
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('min_sessions')
                    ->label('Target Minimum Sesi (Opsional)')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->placeholder('Kosongkan jika tidak ada target sesi')
                    ->helperText('Opsional. Isi sesuai kesepakatan event (misal: 20 atau 40 sesi).')
                    ->rules(['nullable', 'integer', 'min:1']),

                Forms\Components\TextInput::make('min_revenue')
                    ->label('Target Minimum Omzet (Opsional)')
                    ->rupiah(allowNegative: true)
                    ->minValue(1)
                    ->placeholder('Kosongkan jika tidak ada target omzet')
                    ->helperText('Opsional. Isi sesuai kesepakatan event (misal: 1.500.000).')
                    ->rules(['nullable', 'integer', 'min:1']),

                Forms\Components\TextInput::make('agreed_compensation_amount')
                    ->label('Nominal Ganti Rugi yang Disepakati')
                    ->rupiah(allowNegative: true)
                    ->minValue(1)
                    ->visible(fn (Get $get): bool => $get('obligation_status') === SessionReportCompensation::OBLIGATION_HAS)
                    ->required(fn (Get $get): bool => $get('obligation_status') === SessionReportCompensation::OBLIGATION_HAS)
                    ->placeholder('Contoh: 500.000')
                    ->helperText('Diinput manual oleh Admin/Superadmin berdasarkan kesepakatan (bukan kalkulasi otomatis sistem).')
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('agreement_notes')
                    ->label('Catatan Kesepakatan')
                    ->rows(3)
                    ->maxLength(2000)
                    ->placeholder('Contoh: Minimal 20 sesi, apabila tidak tercapai pihak kedua membayar kompensasi Rp500.000.')
                    ->columnSpanFull(),
            ])
            ->statePath('agreementData')
            ->columns([
                'default' => 1,
                'sm' => 2,
            ]);
    }

    public function paymentForm(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('amount')
                    ->label('Nominal Pembayaran')
                    ->rupiah(allowNegative: true)
                    ->required()
                    ->minValue(1)
                    ->live(debounce: 250)
                    ->placeholder('Contoh: 200.000')
                    ->helperText(function (): string {
                        $report = SessionReport::with('compensation.payments')->find($this->reportId);
                        if (! $report) {
                            return '';
                        }
                        $summary = app(SessionCompensationService::class)->evaluateReportPerformance($report);

                        return 'Sisa kewajiban saat ini: ' . RupiahHelper::format($summary['remaining_amount']);
                    }),

                Forms\Components\DatePicker::make('payment_date')
                    ->label('Tanggal Pembayaran')
                    ->default(fn () => now()->toDateString())
                    ->format('Y-m-d')
                    ->displayFormat('d/m/Y')
                    ->native(false)
                    ->required(),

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
                    ->label('Catatan / Keterangan')
                    ->rows(2)
                    ->maxLength(1000)
                    ->placeholder('Opsional, misal: Termin 1 transfer BCA a/n Event Organizer')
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

                Forms\Components\Checkbox::make('confirm_overpayment')
                    ->label('Konfirmasi Kelebihan Pembayaran — Nominal melebihi sisa kewajiban; tetap simpan pembayaran ini.')
                    ->visible(fn (Get $get): bool => $this->wouldExceedObligation($get))
                    ->columnSpanFull(),
            ])
            ->statePath('paymentData')
            ->columns([
                'default' => 1,
                'sm' => 2,
            ]);
    }

    public function openAgreementForm(): void
    {
        $report = SessionReport::with(['cabang', 'compensation'])->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'manageCompensation', 'Hanya Admin dan Superadmin yang dapat mengatur kesepakatan ganti rugi.')) {
            return;
        }

        $this->resetErrorBag();
        $this->showPaymentForm = false;
        $this->editingPaymentId = null;
        $this->fillAgreementForm($report);
        $this->showAgreementForm = true;
    }

    public function cancelAgreementForm(): void
    {
        $this->resetErrorBag();
        $this->showAgreementForm = false;
        $this->fillAgreementForm();
    }

    public function saveAgreement(): void
    {
        /** @var Karyawan|null $user */
        $user = Auth::user();
        $report = SessionReport::with(['cabang', 'compensation'])->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'manageCompensation', 'Hanya Admin dan Superadmin yang dapat menyimpan kesepakatan ganti rugi.') || ! $user instanceof Karyawan) {
            return;
        }

        $state = $this->agreementForm->getState();

        try {
            app(SessionCompensationService::class)->saveAgreement($report, $user, $state);

            $this->showAgreementForm = false;
            $this->fillAgreementForm();

            Notification::make()
                ->title('Kesepakatan ganti rugi berhasil disimpan.')
                ->success()
                ->send();

            $this->dispatch('$refresh');
        } catch (ValidationException $e) {
            throw $this->prefixValidationException($e, 'agreementData');
        } catch (AuthorizationException $e) {
            Notification::make()
                ->title('Akses ditolak')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal menyimpan kesepakatan ganti rugi')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function openPaymentForm(): void
    {
        $report = SessionReport::with(['cabang', 'compensation'])->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'recordCompensationPayment', 'Hanya Admin dan Superadmin yang dapat mencatat pembayaran ganti rugi.')) {
            return;
        }

        if (! $report->compensation || ! $report->compensation->hasObligation()) {
            Notification::make()
                ->title('Tidak ada kewajiban ganti rugi')
                ->body('Aktifkan status "Ada Kewajiban Ganti Rugi" dan isi nominal kesepakatan terlebih dahulu.')
                ->warning()
                ->send();

            return;
        }

        $this->resetErrorBag();
        $this->showAgreementForm = false;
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
            'confirm_overpayment' => false,
        ]);

        $this->showPaymentForm = true;
    }

    public function openEditPayment(int $paymentId): void
    {
        $report = SessionReport::with(['cabang', 'compensation'])->findOrFail($this->reportId);

        if (! $this->authorizeAction($report, 'correctCompensationPayment', 'Hanya Admin dan Superadmin yang dapat mengoreksi pembayaran ganti rugi.')) {
            return;
        }

        $payment = SessionReportCompensationPayment::query()
            ->where('session_report_id', $report->id)
            ->findOrFail($paymentId);

        $this->resetErrorBag();
        $this->showAgreementForm = false;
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
            'confirm_overpayment' => false,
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
        $report = SessionReport::with(['cabang', 'compensation'])->findOrFail($this->reportId);
        $isCorrection = $this->editingPaymentId !== null;
        $ability = $isCorrection ? 'correctCompensationPayment' : 'recordCompensationPayment';
        $denyMsg = $isCorrection
            ? 'Hanya Admin dan Superadmin yang dapat mengoreksi pembayaran ganti rugi.'
            : 'Hanya Admin dan Superadmin yang dapat mencatat pembayaran ganti rugi.';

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
                $title = 'Pembayaran ganti rugi berhasil dicatat.';
            }

            $this->cancelPaymentForm();

            Notification::make()
                ->title($title)
                ->success()
                ->send();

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

    protected function wouldExceedObligation(Get $get): bool
    {
        if ($this->editingPaymentId !== null && $get('status') === SessionReportCompensationPayment::STATUS_VOID) {
            return false;
        }

        $amount = RupiahHelper::toInt($get('amount') ?? 0);
        if ($amount <= 0) {
            return false;
        }

        $compensation = SessionReportCompensation::query()
            ->where('session_report_id', $this->reportId)
            ->first();

        $totalObligation = ($compensation && $compensation->hasObligation())
            ? (int) $compensation->agreed_compensation_amount
            : 0;

        $otherPaidQuery = SessionReportCompensationPayment::query()
            ->where('session_report_id', $this->reportId)
            ->where('status', SessionReportCompensationPayment::STATUS_VALID);

        if ($this->editingPaymentId !== null) {
            $otherPaidQuery->where('id', '!=', $this->editingPaymentId);
        }

        $remaining = max(0, $totalObligation - (int) $otherPaidQuery->sum('amount'));

        return $amount > $remaining;
    }

    protected function authorizeAction(SessionReport $report, string $ability, string $message): bool
    {
        if (! $report->isExpressSharingProfit()) {
            $this->showAgreementForm = false;
            $this->showPaymentForm = false;

            Notification::make()
                ->title('Fitur tidak tersedia')
                ->body('Informasi Ganti Rugi hanya tersedia untuk cabang Express Sharing Profit.')
                ->danger()
                ->send();

            return false;
        }

        $user = Auth::user();
        if (! $user instanceof Karyawan || ! Gate::forUser($user)->allows($ability, $report)) {
            $this->showAgreementForm = false;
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

    protected function fillAgreementForm(?SessionReport $report = null): void
    {
        $report ??= SessionReport::with(['cabang', 'compensation'])->find($this->reportId);

        if (! $report || ! $report->isExpressSharingProfit()) {
            $this->agreementForm->fill([]);

            return;
        }

        $comp = $report->compensation;

        $this->agreementForm->fill([
            'obligation_status' => $comp?->obligation_status ?? SessionReportCompensation::OBLIGATION_NONE,
            'min_sessions' => $comp?->min_sessions,
            'min_revenue' => $comp?->min_revenue,
            'agreed_compensation_amount' => $comp && $comp->hasObligation()
                ? (int) $comp->agreed_compensation_amount
                : null,
            'agreement_notes' => $comp?->agreement_notes,
        ]);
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
            'compensation.payments.recorder',
            'compensation.payments.updater',
            'compensation.payments.paymentMethod',
            'compensation.auditLogs.user',
        ])->find($this->reportId);

        /** @var Karyawan|null $user */
        $user = Auth::user();
        $isExpressSharingProfit = $report?->isExpressSharingProfit() ?? false;
        $canView = $isExpressSharingProfit
            && $report instanceof SessionReport
            && $user instanceof Karyawan
            && Gate::forUser($user)->allows('viewCompensation', $report);

        $canManage = $canView && Gate::forUser($user)->allows('manageCompensation', $report);
        $canRecordPayment = $canView && Gate::forUser($user)->allows('recordCompensationPayment', $report);
        $canCorrectPayment = $canView && Gate::forUser($user)->allows('correctCompensationPayment', $report);

        $summary = ($canView && $report)
            ? app(SessionCompensationService::class)->evaluateReportPerformance($report, $report->compensation)
            : null;

        $payments = $report?->compensation?->payments ?? collect();
        $auditLogs = $report?->compensation?->auditLogs ?? collect();

        return view('livewire.session-report-compensation-panel', [
            'report' => $report,
            'visible' => $canView,
            'canManage' => $canManage,
            'canRecordPayment' => $canRecordPayment,
            'canCorrectPayment' => $canCorrectPayment,
            'summary' => $summary,
            'payments' => $payments,
            'auditLogs' => $auditLogs,
        ]);
    }
}
