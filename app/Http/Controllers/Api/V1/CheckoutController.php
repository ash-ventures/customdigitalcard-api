<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentSetting;
use App\Models\Template;
use App\Models\Voucher;
use App\Services\Billplz\BillplzClient;
use App\Services\Chip\ChipClient;
use App\Services\OrderPaymentService;
use App\Services\TelegramPaymentNotifier;
use App\Support\InvitationSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class CheckoutController extends Controller
{
    public function store(Request $request, BillplzClient $billplz, ChipClient $chip, OrderPaymentService $payments, TelegramPaymentNotifier $telegram): JsonResponse
    {
        $user = auth('sanctum')->user();
        $needsCustomer = Rule::requiredIf(! $user);

        $validated = $request->validate([
            'template' => ['required', 'exists:templates,slug'],
            'package' => ['required', 'exists:packages,slug'],
            'package_version' => ['sometimes', 'string', 'size:64'],
            'voucher_code' => ['nullable', 'string', 'max:40'],
            'invitation_id' => ['nullable', 'integer'],
            'customer' => [$needsCustomer, 'array'],
            'customer.name' => [$needsCustomer, 'string', 'max:120'],
            'customer.phone' => [$needsCustomer, 'string', 'regex:/^\+?[0-9\s-]{8,16}$/'],
            'customer.email' => [$needsCustomer, 'email:rfc', 'max:255'],
            'customer.marketing_consent' => ['nullable', 'boolean'],
        ] + InvitationSupport::contentRules());

        $template = Template::where('slug', $validated['template'])->where('is_active', true)->first();
        $package = Package::where('slug', $validated['package'])->where('is_active', true)->first();

        if (! $template || ! $package) {
            return response()->json([
                'message' => 'Tema atau pakej yang dipilih tidak lagi tersedia. Sila muat semula halaman dan pilih semula.',
                'errors' => ['package' => ['Tema atau pakej yang dipilih tidak lagi tersedia. Sila muat semula halaman dan pilih semula.']],
                'error_code' => 'package_unavailable',
            ], 422);
        }
        if (isset($validated['package_version']) && ! hash_equals($package->catalogVersion(), $validated['package_version'])) {
            return response()->json([
                'message' => 'Harga atau ciri pakej ini telah dikemas kini. Sila muat semula halaman dan semak semula sebelum membayar.',
                'errors' => ['package' => ['Harga atau ciri pakej ini telah dikemas kini. Sila muat semula halaman dan semak semula sebelum membayar.']],
                'error_code' => 'package_changed',
            ], 422);
        }
        if ($template->is_premium && ! $package->premium_templates) {
            return response()->json([
                'message' => 'Tema premium memerlukan pakej Istimewa atau Seri.',
                'errors' => ['package' => ['Tema premium memerlukan pakej Istimewa atau Seri.']],
                'error_code' => 'premium_template_required',
            ], 422);
        }
        $details = $validated['customer'] ?? [];
        $content = $validated['content'];

        // The features ticked in the editor decide the minimum package: a card that uses a feature
        // must buy a package that includes it, otherwise the feature would silently disappear.
        $requiredFeatures = [
            'photobookEnabled' => ['photobook_enabled', 'Fotobuku Polaroid hanya tersedia dalam pakej Seri. Pilih pakej Seri atau matikan halaman Fotobuku.', 'photobook_requires_seri'],
            'rsvpEnabled' => ['rsvp_enabled', 'RSVP hanya tersedia dalam pakej Istimewa atau Seri. Pilih pakej tersebut atau matikan RSVP.', 'rsvp_requires_premium'],
            'showWishes' => ['guestbook_enabled', 'Buku tetamu tidak tersedia dalam pakej ini. Pilih pakej lain atau matikan halaman Ucapan.', 'guestbook_requires_package'],
        ];
        foreach ($requiredFeatures as $key => [$column, $message, $code]) {
            $wanted = $key === 'showWishes' ? ($content[$key] ?? true) : ($content[$key] ?? false);
            if ($wanted && ! $package->{$column}) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['package' => [$message]],
                    'error_code' => $code,
                ], 422);
            }
        }

        if (in_array($content['flow'] ?? 'classic', ['storyboard', 'luxury-scroll'], true) && $package->slug === 'starter') {
            return response()->json([
                'message' => 'Kad mewah memerlukan pakej Istimewa atau Seri.',
                'errors' => ['package' => ['Kad mewah memerlukan pakej Istimewa atau Seri.']],
                'error_code' => 'luxury_flow_required_package',
            ], 422);
        }
        $email = $details['email'] ?? $user?->email;

        $voucher = null;
        $discount = 0;
        $total = (int) $package->price_sen;
        if (filled($validated['voucher_code'] ?? null)) {
            $voucher = Voucher::with('vendor')->where('code', Voucher::normalise($validated['voucher_code']))->first();
            try {
                if (! $voucher) {
                    throw new \InvalidArgumentException('Kod baucar tidak sah.');
                }
                ['discount_sen' => $discount, 'total_sen' => $total] = $voucher->apply($package, $email);
            } catch (\InvalidArgumentException $exception) {
                return response()->json(['message' => $exception->getMessage(), 'errors' => ['voucher_code' => [$exception->getMessage()]]], 422);
            }
        }

        $free = $total === 0;
        $paymentSetting = PaymentSetting::current();
        $provider = $paymentSetting?->provider ?? config('services.payments.provider', 'chip');
        $manualInstructions = $provider === 'manual'
            ? $paymentSetting?->manualInstructions()
            : null;
        $gatewayConfigured = match ($provider) {
            'chip' => $chip->configured(),
            'billplz' => $billplz->configured(),
            'manual' => $manualInstructions !== null
                && (($manualInstructions['qr_url'] ?? null)
                    || (filled($manualInstructions['bank_name'] ?? null)
                        && filled($manualInstructions['account_number'] ?? null))),
            default => false,
        };
        if (! $free && ! $gatewayConfigured) {
            return response()->json(['message' => 'Pembayaran belum dikonfigurasi.'], 503);
        }

        [$order, $customer] = DB::transaction(function () use ($user, $details, $validated, $template, $package, $content, $voucher, $discount, $total, $provider, $manualInstructions) {
            $customer = Customer::capture(
                $details['name'] ?? $user->name,
                $details['email'] ?? $user->email,
                $details['phone'] ?? $user->phone,
                (bool) ($details['marketing_consent'] ?? false),
                'checkout',
                $user,
            );

            $invitation = null;
            if ($user && ! empty($validated['invitation_id'])) {
                $invitation = $user->invitations()
                    ->whereNotIn('status', ['published', 'suspended'])
                    ->findOrFail($validated['invitation_id']);
            }

            $attributes = [
                'template_id' => $template->id,
                'customer_id' => $customer->id,
                'package_id' => $package->id,
                'status' => 'pending_payment',
                'content' => $content,
                'rsvp_enabled' => false,
                'guestbook_enabled' => (bool) $package->guestbook_enabled,
                'rsvp_deadline' => InvitationSupport::rsvpDeadline($content['rsvpDeadline'] ?? null),
                'photobook_enabled' => (bool) $package->photobook_enabled,
            ];

            if ($invitation) {
                if (str_starts_with($invitation->slug, 'draft-')) {
                    $attributes['slug'] = InvitationSupport::finalSlug($content);
                }
                $invitation->update($attributes);
            } else {
                $invitation = Invitation::create($attributes + [
                    'user_id' => $user?->id,
                    'slug' => InvitationSupport::finalSlug($content),
                ]);
            }

            $order = Order::create([
                'user_id' => $user?->id,
                'customer_id' => $customer->id,
                'invitation_id' => $invitation->id,
                'package_id' => $package->id,
                'package_snapshot' => $package->only(['name', 'price_sen', 'currency', 'validity_days_after_event', 'features', 'rsvp_enabled', 'guestbook_enabled', 'photobook_enabled', 'premium_templates']),
                'reference' => 'JK-'.Str::upper(Str::random(12)),
                'voucher_id' => $voucher?->id,
                'voucher_code' => $voucher?->code,
                'vendor_id' => $voucher?->vendor_id,
                'vendor_code' => $voucher?->vendor?->code,
                'subtotal_sen' => $package->price_sen,
                'discount_sen' => $discount,
                'amount_sen' => $total,
                'currency' => $package->currency,
                'status' => 'pending',
                'provider' => $total === 0 ? 'voucher' : $provider,
                'payment_instructions' => $total > 0 && $provider === 'manual' ? $manualInstructions : null,
            ]);

            return [$order, $customer];
        });

        if ($free) {
            $payments->settleFree($order);

            return response()->json(['data' => [
                'order_reference' => $order->reference,
                'payment_url' => null,
                'amount_sen' => 0,
                'status' => 'paid',
            ]], 201);
        }

        if ($provider === 'manual') {
            return response()->json(['data' => [
                'order_reference' => $order->reference,
                'payment_url' => null,
                'amount_sen' => $order->amount_sen,
                'status' => 'pending',
                'payment_provider' => 'manual',
                'payment_instructions' => $order->payment_instructions,
            ]], 201);
        }

        try {
            if ($provider === 'chip') {
                $purchase = $chip->createPurchase($order, $customer, 'Majlis Digital - Pakej '.$package->name);
                $providerReference = $purchase['id'];
                $paymentUrl = $purchase['checkout_url'];
            } else {
                $bill = $billplz->createBill($order, $customer, 'Majlis Digital - Pakej '.$package->name);
                $providerReference = $bill['id'];
                $paymentUrl = $bill['url'];
            }
        } catch (Throwable $exception) {
            report($exception);
            $order->update(['status' => 'failed']);
            $telegram->notify($order->refresh(), 'failed');

            return response()->json(['message' => 'Gerbang pembayaran tidak dapat dihubungi. Sila cuba lagi.'], 502);
        }

        $order->update(['provider_reference' => $providerReference, 'payment_url' => $paymentUrl]);

        return response()->json(['data' => [
            'order_reference' => $order->reference,
            'payment_url' => $order->payment_url,
            'amount_sen' => $order->amount_sen,
            'status' => 'pending',
            'payment_provider' => $provider,
        ]], 201);
    }

    public function status(string $reference, OrderPaymentService $payments): JsonResponse
    {
        $order = Order::query()->where('reference', $reference)->with(['package:id,slug,name', 'invitation'])->first();
        if (! $order) {
            return response()->json(['message' => 'Pesanan tidak ditemui. Sila semak pautan status bayaran anda.'], 404);
        }

        $order = $payments->sync($order)->load('invitation');
        $invitation = $order->invitation;

        return response()->json(['data' => [
            'reference' => $order->reference,
            'status' => $order->status,
            'amount_sen' => $order->amount_sen,
            'discount_sen' => (int) $order->discount_sen,
            'voucher_code' => $order->voucher_code,
            'vendor' => $order->vendor_code
                ? ['code' => $order->vendor_code, 'name' => $order->vendor?->name]
                : null,
            'package' => $order->package->only(['slug', 'name']),
            'paid_at' => $order->paid_at,
            'payment_url' => $order->status === 'pending' ? $order->payment_url : null,
            'payment_provider' => $order->provider,
            'payment_instructions' => $order->status === 'pending' && $order->provider === 'manual'
                ? $order->payment_instructions
                : null,
            'invitation' => [
                'slug' => $invitation->slug,
                'public_path' => $order->status === 'paid' ? InvitationSupport::publicPath($invitation) : null,
                'title' => InvitationSupport::title($invitation),
            ],
        ]]);
    }
}
