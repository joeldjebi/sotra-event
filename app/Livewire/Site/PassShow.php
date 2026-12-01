<?php

namespace App\Livewire\Site;

use App\Actions\Passes\ChooseBoardingStop;
use App\Actions\Passes\SharePass;
use App\Actions\Passes\TransferPass;
use App\Enums\ComplaintCategory;
use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Pass;
use App\Models\Review;
use App\Rules\ValidPhoneNumber;
use App\Services\Finance\RefundPolicy;
use App\Services\Finance\RefundService;
use App\Services\Quality\ComplaintService;
use App\Services\Quality\ReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Mon Pass (SP-14 à SP-19, SP-22, SP-23) : QR signé, montée, retour, « Partager », « Offrir ce Pass », avis et
 * réclamations. Un Pass partagé avec moi s'affiche aussi ici, en consultation (QR, trajet, avis, réclamation).
 */
#[Layout('components.layouts.site')]
#[Title('Mon Pass')]
class PassShow extends Component
{
    public Pass $pass;

    public bool $showGift = false;

    public string $phone = '';

    public ?string $notice = null;

    public bool $showCancel = false;

    public bool $showReview = false;

    /** @var array<string, int> note de 1 à 5 par critère (SP-22) */
    public array $ratings = [];

    public string $comment = '';

    public bool $showComplaint = false;

    public string $category = '';

    public string $details = '';

    /** Détenteur du Pass (sinon : Pass partagé avec moi, ou offert par moi, en consultation). */
    #[Locked]
    public bool $isOwner = true;

    /** owner, shared_with_me ou gifted (Pass offert par moi : sans QR). */
    #[Locked]
    public string $role = Pass::ROLE_OWNER;

    public bool $showShare = false;

    public string $sharePhone = '';

    /** Arrêt du trajet où je monte ('' : au point d'embarquement). */
    public string $stopChoice = '';

    public function mount(Pass $pass): void
    {
        $customer = auth('customer')->user();
        abort_unless($customer instanceof Customer && $pass->isVisibleTo($customer), 404);
        $this->pass = $pass;
        $this->role = (string) $pass->roleFor($customer);
        $this->isOwner = $this->role === Pass::ROLE_OWNER;
        $this->stopChoice = (string) $pass->boarding_stop_id;
    }

    /**
     * « Où montez-vous ? » : arrêt du trajet choisi (même prix, même QR).
     */
    public function updatedStopChoice(ChooseBoardingStop $chooseStop): void
    {
        try {
            $this->pass = $chooseStop->handle($this->pass, $this->customer(), $this->stopChoice !== '' ? (int) $this->stopChoice : null);
        } catch (ApiException $exception) {
            $this->stopChoice = (string) $this->pass->boarding_stop_id;
            $this->notice = $exception->getMessage();

            return;
        }

        $this->notice = $this->pass->boardingStop
            ? "C'est noté : vous montez à {$this->pass->boardingStop->name}, passage du bus vers {$this->pass->boardingStop->passageAt()->format('H\hi')}. Vous serez prévenu à son approche."
            : "C'est noté : vous montez au point d'embarquement, {$this->pass->boardingPoint->place}.";
    }

    /**
     * Partager le Pass : je le garde, la personne le voit aussi (même QR), prévenue par SMS et WhatsApp.
     */
    public function share(SharePass $sharing): void
    {
        $this->validate(['sharePhone' => ['required', 'string', new ValidPhoneNumber]], attributes: ['sharePhone' => 'numéro']);

        try {
            $this->pass = $sharing->share($this->pass, $this->customer(), $this->sharePhone);
        } catch (ApiException $exception) {
            $this->addError('sharePhone', $exception->getMessage());

            return;
        }

        $this->reset(['showShare', 'sharePhone']);
        $this->notice = 'Pass partagé : la personne est prévenue par SMS et WhatsApp, et le retrouve dans ses Pass. Vous le gardez aussi.';
    }

    public function stopSharing(SharePass $sharing): void
    {
        $this->pass = $sharing->stop($this->pass, $this->customer());
        $this->notice = 'Partage arrêté : le Pass n\'apparaît plus chez l\'autre personne.';
    }

    private function customer(): Customer
    {
        $customer = auth('customer')->user();
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }

    public function offer(TransferPass $transfer): Redirector|RedirectResponse|null
    {
        abort_unless($this->isOwner, 403);
        $this->validate(['phone' => ['required', 'string', new ValidPhoneNumber]], attributes: ['phone' => 'numéro']);

        /** @var Customer $customer */
        $customer = auth('customer')->user();

        try {
            $transfer->handle($this->pass, $customer, $this->phone);
        } catch (ApiException $exception) {
            $this->addError('phone', $exception->getMessage());

            return null;
        }

        session()->flash('flash', "Pass {$this->pass->code} offert : il a été envoyé au bénéficiaire par SMS et WhatsApp.");

        return $this->redirectRoute('site.passes.index');
    }

    /**
     * Annuler le Pass et être remboursé (SP-25, RG-18, RG-19).
     */
    public function cancelPass(RefundPolicy $policy, RefundService $refunds): void
    {
        abort_unless($this->isOwner, 403);
        $quote = $policy->quote($this->pass);

        if (! $quote['allowed'] || $quote['reason'] === null) {
            $this->showCancel = false;
            $this->notice = $quote['message'];

            return;
        }

        $refund = $refunds->cancel($this->pass, $quote['reason']);
        $this->pass->refresh();
        $this->showCancel = false;
        $this->notice = 'Pass annulé. Remboursement de '.number_format($refund->amount, 0, ',', ' ').' FCFA en cours sur votre moyen de paiement.';
    }

    /**
     * Avis après le trajet (SP-22).
     */
    public function sendReview(ReviewService $reviews): void
    {
        abort_if($this->role === Pass::ROLE_GIFTED, 403);
        $rules = array_fill_keys(array_map(fn (string $key): string => "ratings.{$key}", array_keys(Review::CRITERIA)), ['required', 'integer', 'between:1,5']);
        $this->validate($rules + ['comment' => ['nullable', 'string', 'max:1000']], ['ratings.*.required' => 'Donnez une note.']);

        try {
            /** @var array{punctuality: int, comfort: int, courtesy: int, driving: int, information: int} $ratings */
            $ratings = array_map('intval', array_intersect_key($this->ratings, Review::CRITERIA));
            $reviews->submit($this->pass, $ratings, $this->comment);
        } catch (ApiException $exception) {
            $this->addError('comment', $exception->getMessage());

            return;
        }

        $this->reset(['showReview', 'ratings', 'comment']);
        $this->notice = 'Merci pour votre avis !';
    }

    /**
     * Réclamation liée au Pass (SP-23).
     */
    public function sendComplaint(ComplaintService $complaints): void
    {
        abort_if($this->role === Pass::ROLE_GIFTED, 403);
        $this->validate([
            'category' => ['required', Rule::enum(ComplaintCategory::class)],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
        ], attributes: ['category' => 'motif', 'details' => 'description']);

        try {
            $complaint = $complaints->open($this->pass, ComplaintCategory::from($this->category), $this->details, $this->customer());
        } catch (ApiException $exception) {
            $this->addError('details', $exception->getMessage());

            return;
        }

        $this->reset(['showComplaint', 'category', 'details']);
        $this->notice = "Réclamation {$complaint->number} enregistrée. Vous recevrez la réponse par SMS.";
    }

    public function render(): View
    {
        return view('livewire.site.pass-show', [
            'pass' => $this->pass->load(['event.venue', 'event.dropZones', 'boardingPoint.stops', 'boardingStop.boardingPoint', 'outboundMission', 'holder', 'sharedWith']),
            'offeredBy' => $this->role === Pass::ROLE_GIFTED ? null : $this->pass->offeredBy(),
            'canReview' => app(ReviewService::class)->canReview($this->pass),
            'cancellation' => app(RefundPolicy::class)->quote($this->pass),
            'refund' => $this->pass->refund,
            'review' => $this->pass->review,
            'complaints' => $this->pass->complaints()->withoutGlobalScopes()->latest('id')->get(),
            'criteria' => Review::CRITERIA,
            'categories' => ComplaintCategory::options(),
        ]);
    }
}
