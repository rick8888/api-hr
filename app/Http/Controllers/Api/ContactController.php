<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\DTO\Company\CompanyData;
use App\Application\Services\CompanyService;
use App\Domain\Platform\Models\ContactRequest;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contact\StoreContactRequest;
use App\Models\User;
use App\Notifications\ContactFormReceived;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ContactController extends Controller
{
    public function store(StoreContactRequest $request): JsonResponse
    {
        $contact = $request->validated();

        ContactRequest::create([
            ...$contact,
            'status' => 'new',
            'ip_address' => $request->ip(),
        ]);

        $recipients = User::query()
            ->where('role', 'super_admin')
            ->whereNotNull('email')
            ->pluck('email')
            ->filter()
            ->unique();

        $notification = new ContactFormReceived($contact);
        foreach ($recipients as $recipient) {
            Notification::route('mail', $recipient)->notify($notification);
        }

        return response()->json([
            'message' => 'Votre demande a été envoyée.',
        ], Response::HTTP_ACCEPTED);
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $status = $request->query('status');

        $items = ContactRequest::query()
            ->when(
                is_string($status) && in_array($status, ContactRequest::STATUSES, true),
                fn ($query) => $query->where('status', $status),
            )
            ->latest()
            ->limit(500)
            ->get();

        return response()->json([
            'data' => $items,
            'meta' => [
                'unread' => ContactRequest::query()->where('status', 'new')->count(),
            ],
        ]);
    }

    public function update(Request $request, ContactRequest $contactRequest): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ContactRequest::STATUSES)],
        ]);

        $contactRequest->status = $validated['status'];
        if ($validated['status'] !== 'new' && $contactRequest->read_at === null) {
            $contactRequest->read_at = now();
        }
        if ($validated['status'] === 'new') {
            $contactRequest->read_at = null;
        }
        $contactRequest->save();

        return response()->json(['data' => $contactRequest]);
    }

    public function createTenant(Request $request, ContactRequest $contactRequest, CompanyService $companyService): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        if ($contactRequest->created_company_id === null) {
            $validated = $request->validate([
                'country_id' => ['required', 'integer', 'exists:countries,id'],
                'company_name' => ['required', 'string', 'max:160'],
            ]);

            $contactName = trim($contactRequest->name);
            $company = $companyService->create(CompanyData::fromArray([
                'country_id' => $validated['country_id'],
                'name' => $validated['company_name'],
                'code' => 'CONTACT-'.$contactRequest->id,
                'email' => $contactRequest->email,
                'primary_contact' => [
                    'first_name' => $contactName,
                    'email' => $contactRequest->email,
                    'password' => Str::random(48),
                ],
            ]));

            $contactRequest->created_company_id = $company->id;
            $contactRequest->save();
        }

        $status = Password::sendResetLink(['email' => $contactRequest->email]);
        if ($status !== Password::RESET_LINK_SENT) {
            $httpStatus = $status === Password::RESET_THROTTLED
                ? Response::HTTP_TOO_MANY_REQUESTS
                : Response::HTTP_UNPROCESSABLE_ENTITY;

            return response()->json([
                'message' => $status === Password::RESET_THROTTLED
                    ? 'Une invitation récente a déjà été envoyée. Veuillez réessayer plus tard.'
                    : 'Le lien d’invitation n’a pas pu être envoyé.',
                'data' => $contactRequest->fresh(),
            ], $httpStatus);
        }

        return response()->json([
            'message' => 'Le compte tenant a été créé et le lien d’invitation envoyé.',
            'data' => $contactRequest->fresh(),
        ]);
    }

    public function destroy(Request $request, ContactRequest $contactRequest): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $contactRequest->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    private function ensureSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'super_admin', Response::HTTP_FORBIDDEN);
    }
}
