<?php

namespace App\Http\Requests;

use App\Enums\GoodsReceiptNonconformanceEnums;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Booking a delivery in at the gate.
 *
 * Every field is optional except the two checks, and they are optional in the sense that matters: the
 * request may say "not checked" by sending null, and that is recorded as not checked rather than
 * silently as a pass. What is refused is a contradiction - a clean receipt that also names something
 * wrong with the load.
 *
 * No files here. The mill certificates belong to the same screen but not to the same request: they are
 * rows of their own (App\Models\MaterialCertificate), they arrive a handful at a time and sometimes the
 * morning after the steel, and uploading them through material.certificates.store keeps this a plain
 * form post that a 20MB scan cannot fail.
 */
class ReceiveOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        //Whose order this is, and whether it has been sent, are both settled in the controller - this
        //is only the shape of the body
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            //What the driver handed over. Merchants' docket formats vary wildly, so this is a string
            'docket_number' => ['nullable', 'string', 'max:191'],

            /*
             * Tri-state, and not even required to be present.
             *
             * Null is a real answer here - "the steel arrived and nobody has checked it yet" - so a
             * body that omits these books the delivery in with both checks unanswered, which is
             * exactly what Order::receiptAccepted() then reports. Demanding the keys would buy
             * nothing, since null is permitted anyway, and would turn a bare "it's here" into a 422
             * at a gate with a truck waiting.
             */
            'quantity_verified' => ['nullable', 'boolean'],
            'grade_verified' => ['nullable', 'boolean'],

            'nonconformance' => ['nullable', Rule::enum(GoodsReceiptNonconformanceEnums::class)],
            //Long enough for "two bars short, Kev is chasing Monday's load", short enough to stay a note
            'note' => ['nullable', 'string', 'max:500'],

            /*
             * The day the steel actually arrived, when that is not today. Booking a Friday load in on
             * Monday used to measure it as three days late, because the measurement took the day of the
             * press. Never in the future, and not older than the window a late entry is plausible for.
             */
            'delivered_on' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:'.now()->subDays(60)->toDateString()],
        ];
    }

    public function after(): array
    {
        return [
            /*
             * "Other" with nothing beside it records that something was wrong and nothing about what -
             * the one entry nobody can act on later. Same rule, and the same reason, as
             * RemoveOffcutRequest.
             */
            function (Validator $validator) {
                $reason = $this->nonconformance();

                if ($reason?->requiresNote() && $this->note() === null) {
                    $validator->errors()->add('note', 'Say what was wrong with the delivery.');
                }
            },

            /*
             * A receipt that passes both checks and still names a fault is two answers to one question,
             * and whichever of them a later reader believes, the other one was recorded for nothing.
             * The person at the gate meant one of the two, so they are asked which.
             */
            function (Validator $validator) {
                $bothPassed = $this->checkAnswer('quantity_verified') === true
                    && $this->checkAnswer('grade_verified') === true;

                if ($bothPassed && $this->nonconformance() !== null) {
                    $validator->errors()->add(
                        'nonconformance',
                        'This receipt says the quantity and the grade were both correct, so it cannot '
                        .'also record a problem with the load. Clear whichever one is wrong.',
                    );
                }
            },

            /*
             * The mirror image: a check that FAILED with no fault named. Only a named fault holds the
             * offcuts back (Order::HOLDING_NONCONFORMANCES), so "grade wrong" with the reason left
             * blank booked the steel in as accepted stock - the receipt said not accepted and the nest
             * went on cutting from it. Say what was wrong, which is also what the hold hangs off.
             */
            function (Validator $validator) {
                $failed = $this->checkAnswer('quantity_verified') === false
                    || $this->checkAnswer('grade_verified') === false;

                if ($failed && $this->nonconformance() === null) {
                    $validator->errors()->add(
                        'nonconformance',
                        'A check failed, so say what was wrong with the load.',
                    );
                }
            },
        ];
    }

    /**
     * One of the two checks as the form said it, whatever shape it arrived in.
     *
     * "1" and "true" are as good as true to the boolean rule, so a strict === against the raw input
     * let a form-encoded post slip past the contradiction check above.
     */
    private function checkAnswer(string $key): ?bool
    {
        $value = $this->input($key);

        //Unanswered is not failed: filter_var reads null and '' as false
        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    public function deliveredOn(): ?\Illuminate\Support\Carbon
    {
        $value = $this->validated('delivered_on');

        return $value === null ? null : \Illuminate\Support\Carbon::parse($value);
    }

    public function docketNumber(): ?string
    {
        return $this->trimmedOrNull('docket_number');
    }

    public function quantityVerified(): ?bool
    {
        $value = $this->validated('quantity_verified');

        return $value === null ? null : (bool) $value;
    }

    public function gradeVerified(): ?bool
    {
        $value = $this->validated('grade_verified');

        return $value === null ? null : (bool) $value;
    }

    public function nonconformance(): ?GoodsReceiptNonconformanceEnums
    {
        return GoodsReceiptNonconformanceEnums::tryFrom((string) $this->input('nonconformance'));
    }

    public function note(): ?string
    {
        return $this->trimmedOrNull('note');
    }

    private function trimmedOrNull(string $key): ?string
    {
        $value = trim((string) $this->validated($key));

        return $value === '' ? null : $value;
    }
}
