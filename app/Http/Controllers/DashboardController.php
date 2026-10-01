<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Transaction;
use App\Models\CustomerVoucher;
use App\Models\Customer;
use App\Models\Agent;
use App\Models\VoucherCategory;
use App\Models\MerchantVoucherCategory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;  // Correct import for Request
use App\Models\Merchant;
use App\Models\MerchantBranch;
use App\Models\VoucherRedemption;
use Illuminate\Support\Facades\Auth;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Models\AppAdvert;
use App\Models\AppEvent;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log; 
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use App\Models\ReferralMsisdn;
use Illuminate\Support\Str;
use App\Models\PrintJob;

class DashboardController extends Controller {
	/**
	 * Create a new controller instance.
	 *
	 * @return void
	 */
	public function __construct() {
		date_default_timezone_set(get_option('timezone', 'Asia/Dhaka'));
	}

	/**
	 * Show the application dashboard.
	 *
	 * @return \Illuminate\Contracts\Support\Renderable
	 */

    public function privacy_policy()
    {
        return view('admin.privacy_policy');
    }

    public function printJobList($agentCode)
    {
        return PrintJob::where('agent_code',$agentCode)
            ->latest()
            ->take(10)
            ->get();
    }

    ///////////////////////////////////////////////////////////////////////////////////

    public function referralMsisdn(Request $request)
    {
        Log::info('Incoming referralMsisdn request', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'client_ip' => $request->ip(),
            'headers' => $request->headers->all(),
            'body' => $request->all(),
        ]);

        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|string|exists:customers,id', // Changed to customers table
            'referer_msisdn' => 'required|string|regex:/^\d{9,12}$/',
            'referee_msisdn' => 'required|string|regex:/^\d{9,12}$/',
        ]);

        if ($validator->fails()) {
            $response = [
                'success' => false,
                'status_message' => 'Validation failed',
                'error' => $validator->errors()->first(),
            ];
            Log::warning('Referral validation failed', [
                'errors' => $validator->errors()->toArray(),
                'response' => $response,
            ]);
            return response()->json($response, 422);
        }      

        if (ReferralMsisdn::where('referee_msisdn', $request->referee_msisdn)->exists()) {
            $response = [
                'success' => false,
                'status_message' => 'Referral failed',
                'error' => 'This phone number has already been referred',
            ];
            Log::warning('Referral already exists', [
                'referee_msisdn' => $request->referee_msisdn,
                'response' => $response,
            ]);
            return response()->json($response, 400);
        }

        try {
            $referral = ReferralMsisdn::create([
                'referral_id' => Str::uuid()->toString(),
                'customer_id' => $request->customer_id,
                'referer_msisdn' => $request->referer_msisdn,
                'referee_msisdn' => $request->referee_msisdn,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $response = [
                'success' => true,
                'status_message' => 'Referral submitted successfully',
                'referral_id' => $referral->referral_id,
            ];
            Log::info('Referral created successfully', [
                'referral_id' => $referral->referral_id,
                'response' => $response,
            ]);
            return response()->json($response, 201);
        } catch (\Exception $e) {
            $response = [
                'success' => false,
                'status_message' => 'Failed to submit referral',
                'error' => $e->getMessage(),
            ];
            Log::error('Failed to create referral', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'response' => $response,
            ]);
            return response()->json($response, 500);
        }
    }

 ////////////////////////// merchant logos //////////////////////////////////////////////
 
    public function merchantlogo_index()
    {
        $merchants = Merchant::latest()->paginate(10);
        return view('admin.merchantlogo.index', compact('merchants'));
    }

    public function merchantlogo_create()
    {
        return view('admin.merchantlogo.create');
    }

    public function merchantlogo_store(Request $request)
    {
        Log::info('merchantlogo_store method called', $request->all());

        try {
            $request->validate([
                'merchant_id' => 'required|exists:merchants,id',
                'image' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            ]);

            Log::info('Validation passed', $request->all());

            // Handle image upload to public/assets/logos
            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/logos/' . $imageName;
                $image->move(public_path('assets/logos'), $imageName);
                Log::info('Logo uploaded', ['path' => $imagePath]);
            } else {
                Log::error('Logo upload failed', ['file' => $request->file('image')]);
                throw new \Exception('Invalid image file');
            }

            // Update the Merchant record with the logo_url
            Merchant::where('id', $request->merchant_id)->update([
                'logo_url' => $imagePath,
            ]);

            Log::info('Merchant logo updated successfully', ['merchant_id' => $request->merchant_id, 'logo_url' => $imagePath]);

            return redirect()->route('dashboard.merchantlogo.index')->with('success', 'Logo uploaded successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            Log::error('Error in merchantlogo_store', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to upload logo: ' . $e->getMessage())->withInput();
        }
    }

    public function merchantlogo_edit(AppAdvert $advert)
    {
        return view('admin.merchantlogo.edit', compact('advert'));
    }

    public function merchantlogo_update(Request $request, AppAdvert $advert)
    {
        \Log::info('appadvert_update method called', $request->all());

        try {
            $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'link' => 'nullable|url',
                'metadata' => 'nullable|json',
                'is_active' => 'nullable|in:on,off',
            ]);

            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                // Delete old image
                if (File::exists(public_path($advert->image_path))) {
                    File::delete(public_path($advert->image_path));
                }
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/adverts/' . $imageName;
                $image->move(public_path('assets/adverts'), $imageName);
                $advert->image_path = $imagePath;
            }

            $advert->update([
                'title' => $request->title,
                'description' => $request->description,
                'link' => $request->link,
                'metadata' => $request->metadata,
                'is_active' => $request->has('is_active'),
            ]);

            return redirect()->route('dashboard.appadverts.index')->with('success', 'Advert updated successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Error in appadvert_update', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to update advert: ' . $e->getMessage())->withInput();
        }
    }

    public function merchantlogo_destroy(AppAdvert $advert)
    {
        if (File::exists(public_path($advert->image_path))) {
            File::delete(public_path($advert->image_path));
        }
        $advert->delete();
        return redirect()->route('dashboard.merchantlogo.index')->with('success', 'Advert deleted successfully.');
    }


 ///////////////////////end merchant logos /////////////////////////////////////////////   


/////////////////////////////////// App Adverts//////////////////////////////////////////

public function appadvert_index()
    {
        $adverts = AppAdvert::latest()->paginate(10);
        return view('admin.adverts.index', compact('adverts'));
    }

    public function appadvert_create()
    {
        return view('admin.adverts.create');
    }

    public function appadvert_store(Request $request)
    {
        \Log::info('appadvert_store method called', $request->all());

        try {
            $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'image' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'link' => 'nullable|url',
                'metadata' => 'nullable|json',
                'is_active' => 'nullable|in:on,off',
            ]);

            \Log::info('Validation passed', $request->all());

            // Handle image upload to public/assets/adverts
            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/adverts/' . $imageName;
                $image->move(public_path('assets/adverts'), $imageName);
                \Log::info('Image uploaded', ['path' => $imagePath]);
            } else {
                \Log::error('Image upload failed', ['file' => $request->file('image')]);
                throw new \Exception('Invalid image file');
            }

            AppAdvert::create([
                'title' => $request->title,
                'description' => $request->description,
                'image_path' => $imagePath,
                'link' => $request->link,
                'metadata' => $request->metadata,
                'is_active' => $request->has('is_active'),
            ]);

            \Log::info('Advert created successfully', ['title' => $request->title]);

            return redirect()->route('dashboard.appadverts.index')->with('success', 'Advert created successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Error in appadvert_store', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to create advert: ' . $e->getMessage())->withInput();
        }
    }

    public function appadvert_edit(AppAdvert $advert)
    {
        return view('admin.adverts.edit', compact('advert'));
    }

    public function appadvert_update(Request $request, AppAdvert $advert)
    {
        \Log::info('appadvert_update method called', $request->all());

        try {
            $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'link' => 'nullable|url',
                'metadata' => 'nullable|json',
                'is_active' => 'nullable|in:on,off',
            ]);

            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                // Delete old image
                if (File::exists(public_path($advert->image_path))) {
                    File::delete(public_path($advert->image_path));
                }
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/adverts/' . $imageName;
                $image->move(public_path('assets/adverts'), $imageName);
                $advert->image_path = $imagePath;
            }

            $advert->update([
                'title' => $request->title,
                'description' => $request->description,
                'link' => $request->link,
                'metadata' => $request->metadata,
                'is_active' => $request->has('is_active'),
            ]);

            return redirect()->route('dashboard.appadverts.index')->with('success', 'Advert updated successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Error in appadvert_update', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to update advert: ' . $e->getMessage())->withInput();
        }
    }

    public function appadvert_destroy(AppAdvert $advert)
    {
        if (File::exists(public_path($advert->image_path))) {
            File::delete(public_path($advert->image_path));
        }
        $advert->delete();
        return redirect()->route('dashboard.appadverts.index')->with('success', 'Advert deleted successfully.');
    }


    // New Event methods
    public function appevent_index()
    {
        $events = AppEvent::latest()->paginate(10);
        return view('admin.appevents.index', compact('events'));
    }

    public function appevent_create()
    {
        return view('admin.appevents.create');
    }

    public function appevent_store(Request $request)
    {
        \Log::info('appevent_store method called', $request->all());

        try {
            $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'image' => 'required|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'link' => 'nullable|url',
                'metadata' => 'nullable|json',
                'is_active' => 'nullable|in:on,off',
            ]);

            \Log::info('Validation passed', $request->all());

            // Handle image upload to public/assets/events
            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/events/' . $imageName;
                $image->move(public_path('assets/events'), $imageName);
                \Log::info('Image uploaded', ['path' => $imagePath]);
            } else {
                \Log::error('Image upload failed', ['file' => $request->file('image')]);
                throw new \Exception('Invalid image file');
            }

            AppEvent::create([
                'title' => $request->title,
                'description' => $request->description,
                'image_path' => $imagePath,
                'link' => $request->link,
                'metadata' => $request->metadata,
                'is_active' => $request->has('is_active'),
            ]);

            \Log::info('Event created successfully', ['title' => $request->title]);

            return redirect()->route('dashboard.appevents.index')->with('success', 'Event created successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Error in appevent_store', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to create event: ' . $e->getMessage())->withInput();
        }
    }

    public function appevent_edit(AppEvent $event)
    {
        return view('admin.appevents.edit', compact('event'));
    }

    public function appevent_update(Request $request, AppEvent $event)
    {
        \Log::info('appevent_update method called', $request->all());

        try {
            $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'link' => 'nullable|url',
                'metadata' => 'nullable|json',
                'is_active' => 'nullable|in:on,off',
            ]);

            if ($request->hasFile('image') && $request->file('image')->isValid()) {
                // Delete old image
                if (File::exists(public_path($event->image_path))) {
                    File::delete(public_path($event->image_path));
                }
                $image = $request->file('image');
                $imageName = time() . '_' . $image->getClientOriginalName();
                $imagePath = 'assets/events/' . $imageName;
                $image->move(public_path('assets/events'), $imageName);
                $event->image_path = $imagePath;
            }

            $event->update([
                'title' => $request->title,
                'description' => $request->description,
                'link' => $request->link,
                'metadata' => $request->metadata,
                'is_active' => $request->has('is_active'),
            ]);

            return redirect()->route('dashboard.appevents.index')->with('success', 'Event updated successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed', ['errors' => $e->errors()]);
            return back()->withErrors($e->errors())->withInput();
        } catch (\Exception $e) {
            \Log::error('Error in appevent_update', ['message' => $e->getMessage()]);
            return back()->with('error', 'Failed to update event: ' . $e->getMessage())->withInput();
        }
    }

    public function appevent_destroy(AppEvent $event)
    {
        if (File::exists(public_path($event->image_path))) {
            File::delete(public_path($event->image_path));
        }
        $event->delete();
        return redirect()->route('dashboard.appevents.index')->with('success', 'Event deleted successfully.');
    }


////////////////////////////end of App Adverts///////////////////////////////////////////    

public function index()
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->take(10)->get();
    $data['coupon_customers'] = Customer::where('user_type','customer')->orderBy('created_at', 'desc')->take(10)->get();
    $data['total_customers'] = Customer::where('user_type','customer')->count();
    $data['total_merchants'] = Merchant::where('status','active')->count();
    $data['total_agents'] = Agent::where('status','active')->count();
    $data['total_branches'] = MerchantBranch::where('status','active')->count();
    $data['sum_customer_vouchers'] = CustomerVoucher::where('status','active')->where('current_state','active')->sum('amount');
    $data['sum_voucher_redemption'] = VoucherRedemption::where('status','PAYOUT SUCCESSFUL')->sum('amount');

    $data['vouchers'] = CustomerVoucher::orderBy('updated_at', 'desc')->paginate(10);
    $data['expiring_vouchers'] = CustomerVoucher::whereNotNull('voucher_expiry_reminder_sms')
        ->where('voucher_expiry_reminder_sms', '!=', '')
        ->orderBy('updated_at', 'desc')
        ->paginate(10);

    // Top 5 Voucher Stats Calculation
        /*
    $totalCount = CustomerVoucher::count();

    $topVouchers = CustomerVoucher::select('voucher_name', DB::raw('COUNT(*) as total'))
        ->groupBy('voucher_name')
        ->orderByDesc('total')
        ->limit(5)
        ->get();
        */

    $startDate = Carbon::create(2025, 4, 1);

    $totalCount = CustomerVoucher::whereDate('created_at', '>=', $startDate)->count();

    $topVouchers = CustomerVoucher::select('voucher_name', DB::raw('COUNT(*) as total'))
        ->whereDate('created_at', '>=', $startDate)
        ->groupBy('voucher_name')
        ->orderByDesc('total')
        ->limit(5)
        ->get();    

    foreach ($topVouchers as $index => $voucher) {
        $percentage = $totalCount > 0 ? round(($voucher->total / $totalCount) * 100, 2) : 0;
        $rank = $index + 1;

        $data["voucher{$rank}_name"] = $voucher->voucher_name;
        $data["voucher{$rank}_percentage"] = $percentage . '%';
    }    

    // Fetch wallet balance via API
    try {
        $client = new Client();
        $headers = [
            'Accept' => 'application/json',
            'Cookie' => 'XSRF-TOKEN=eyJpdiI6IjU0ZStXS2JPS0w2SU94VXMvNXhTQXc9PSIsInZhbHVlIjoiNTY1MU9iU2FaRlVXaGtoZmEwam1ONjJCNVFBSU03aVZlNW9RMXM3U0g1bGE3RDhSb3pDVTBEL0Z4SkpsdU02cHNQSGE0aEtXR0NkQmJxVHJXK2g2NVA0YXgvNHlhVkgycUhRTVFOTDRqaE90UUFuWDlZcSt2M1Z4OEhpc1dsei8iLCJtYWMiOiI2MjE2MzUwMGM4Y2I2NmQzMzczMDUxYmM1ODczOWUxYmQxN2YyNTA1ZjU4MTBhNjA2NzEzOGIxYTE1NDJmYmU5IiwidGFnIjoiIn0%3D; mambopay_congobrazaville_session=eyJpdiI6ImFtNXIyQlpZSWxWR3cwMlJJbGdvenc9PSIsInZhbHVlIjoiWVF5ZTBtTmk1NzI4eThxVVdqTlVOSlhSdFpJZWdsWjQ4SVR0WExZRXBTeGZqRzNHVUYzWEE4U3p2Z1FDd3ZEaW4rcUYwZ2hnYWNDZ0FoVmI1bXVIU2svTEFNVXVQZ1FaQnp4c2NEdW1MVjNCdDF4MGUyWWc0K1JVVEtwZTd3RFYiLCJtYWMiOiIyN2Q1ZjQ4ZWU1YzllNGI1OTU1NDc0MzAyMWQwOGE3ODNiNWRhZDAzM2E5NGQ5NmI1MjM1NjNhYmQyNjBlNjE2IiwidGFnIjoiIn0%3D' // your full cookie here
        ];

        $request = new GuzzleRequest('GET', 'https://api.mambopay.net/api/collection-wallet-balance', $headers);
        $res = $client->sendAsync($request)->wait();

        $walletResponse = json_decode($res->getBody(), true);
        $data['wallet_balance'] = $walletResponse['availableBalance'] ?? 'N/A';
    } catch (\Exception $e) {
        $data['wallet_balance'] = 'Could not fetch balance';
        // Log::error('Wallet balance fetch error: ' . $e->getMessage());
    }

    return view("admin_dashboard.dashboard", $data);
}




       public function merchantLogin(Request $request) 
{
    $request->validate([
        'email' => 'required|email',
        'password' => 'required',
    ]);

    $merchant = Merchant::where('email', $request->email)->first();

    if ($merchant && Hash::check($request->password, $merchant->password)) {
        // Store session
        session(['merchant_id' => $merchant->id]);

        $data = [];

        // Remove the user_type check block if you don't have it here
        
        $data['merchant'] = $merchant;
        $data['coupon_transactions'] = VoucherRedemption::where('merchant_id', $merchant->id)
        ->orderBy('created_at', 'desc')
        ->limit(10)
        ->get()
        ->map(function ($txn) {
            $customer = CustomerVoucher::where('voucher_code', $txn->voucher_code)->first();
            $txn->customer_name = $customer ? $customer->customer_name : 'N/A';
            return $txn;
        });

        $data['coupon_customers'] = Customer::where('user_type','customer')->orderBy('created_at', 'desc')->take(10)->get();
        $data['agents'] = Agent::where('merchant_id',$merchant->id)->where('status','active')->orderBy('created_at', 'desc')->take(10)->get();
        $data['total_customers'] = Customer::where('user_type','customer')->count();
        $data['total_merchants'] = Merchant::where('status','active')->count();
        $data['total_agents'] = Agent::where('merchant_id',$merchant->id)->where('status','active')->count();
        $data['total_branches'] = MerchantBranch::where('merchant_id',$merchant->id)->where('status','active')->count();
        $data['sum_customer_vouchers'] = CustomerVoucher::where('status','active')->where('current_state','active')->sum('amount');
        $data['sum_voucher_redemption'] = VoucherRedemption::where('merchant_id',$merchant->id)->where('status','PAYOUT SUCCESSFUL')->sum('amount');
        $data['total_voucher_redemption'] = VoucherRedemption::where('merchant_id',$merchant->id)->where('status','PAYOUT SUCCESSFUL')->count();

        return view("admin_dashboard.merchant_dashboard", $data);
    }

    return back()->withErrors(['email' => 'Invalid login merchant credentials.']);
}




    

	public function merchant_store(Request $request)
{
	$user = auth()->user();
		$user_type = $user->user_type;
		$data = array();

		if ($user_type == 'customer') {
			$data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
				->limit('10')
				->orderBy('trans_date', 'desc')
				->get();
			$data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
		} else {
			$data['recent_transactions'] = Transaction::limit('10')
				->orderBy('trans_date', 'desc')
				->get();
			$data['total_customer'] = Member::count();
		}

    $request->validate([
        'merchant_name' => 'required|string|max:255',
        'msisdn' => 'required|string|max:20',
        'email' => 'required|email|unique:merchants,email',
        'address' => 'required|string|max:255',
        'category_id' => 'required|integer',
        'account_number' => 'required|string|max:255',
        'status' => 'required|in:active,inactive',
        'merchant_ranking' => 'nullable', // ✅ ensure unique ranking
    ]);

    $ranking = $request->merchant_ranking;

	if (in_array($ranking, ['1','2','3','4','5','6','7','8'])) {
	    $exists = Merchant::where('ranking', $ranking)->exists();
	    if ($exists) {
	        return redirect()->route('backend.voucher_admin.merchants')->with('error', 'Merchant With the same ranking already exists.');
	    }
	}

    $merchant = new Merchant();
    $merchant->merchant_name = $request->merchant_name;
    $merchant->msisdn = $request->msisdn;
    $merchant->email = $request->email;
    $merchant->ussd_display = $request->ussd_visibility;
    $merchant->address = $request->address;
    $merchant->category_id = $request->category_id;
    $merchant->account_number = $request->account_number;
    $merchant->status = $request->status;
    $merchant->created_by = Auth::user()->name;
    $merchant->ranking = $ranking;
    // Set default password hashed
    $merchant->password = Hash::make('1234567890');
    $merchant->save();

    //create merchant-voucher-category entry

    // Get the merchant_id of the newly created merchant
    $merchant_id = $merchant->id;

    // Create the merchant-voucher-category entry
    $merchant_voucher_category = new MerchantVoucherCategory();
    $merchant_voucher_category->merchant_id = $merchant_id;  // Use the newly created merchant's ID
    $merchant_voucher_category->voucher_id = $request->category_id; // Assuming the category_id is the voucher_id
    $merchant_voucher_category->save();

    return redirect()->route('backend.voucher_admin.merchants')->with('success', 'Merchant created successfully.');
}

public function branch_store(Request $request)
    {
        // Validate request data
        $request->validate([
            'branch_contact' => 'required|string|max:255',
            'merchant_id' => 'required|exists:merchants,id', 
            'collection_msisdn' => 'required|string|max:15',
            'branch_address' => 'required|string|max:255',
            'branch_administrator' => 'required|string|max:255',
            'branch_contact' => 'required|string|max:50|unique:merchant_branches,branch_contact',
            'status' => 'required|in:active,inactive',
        ]);

        // Store new branch
        MerchantBranch::create([
            'branch_name' => $request->branch_name,
            'merchant_id' => $request->merchant_id,
            'collection_msisdn' => $request->collection_msisdn,
            'branch_address' => $request->branch_address,
            'branch_administrator' => $request->branch_administrator, // Assuming the admin is the merchant name
            'branch_contact' => $request->branch_contact, // Assuming the contact is the MSISDN
            'status' => $request->status,
        ]);

        return redirect()->route('admin_dashboard.branches')->with('success', 'Branch added successfully.');
    }


public function agent_store(Request $request)
{
    // Validate the input
    $request->validate([
        'msisdn' => 'required|string|max:255',
        'agent_name' => 'required|string|max:255',
        'merchant_id' => 'required|exists:merchants,id',
        'branch_id' => 'required|string|max:255',
    ]);

    // Retrieve the customer using the MSISDN
    $customer = Customer::where('msisdn', $request->msisdn)->first();

    // If the customer doesn't exist, return an error message
    // If the customer doesn't exist, create a new one
     // If the customer does not exist, create a new one
    if (!$customer) {
        $customer = new Customer();
        $customer->msisdn = $request->msisdn;
        $customer->first_name = $request->agent_name;  // You can add more fields as necessary
        $customer->last_name = 'N/A for Agents';
        $customer->gender = 'N/A for Agents';  // Example field
        $customer->date_of_birth = 'N/A for Agents';  // Example field
        $customer->status = 'active'; // Assuming the default status is active
        $customer->user_type = 'customer'; // This is based on your customer table setup
        
        // Save the new customer
        $customer->save();
    }

    // Check if the customer user_type is 'customer', then change to 'merchant_agent'
    if ($customer->user_type === 'customer') {
        $customer->user_type = 'merchant_agent'; // Update the user_type
        $customer->save(); // Save the updated user_type
    }

    // Now, check if the user is already a 'merchant_agent'
    if ($customer->user_type === 'merchant_agent') {
        // Check if the customer already exists in the agent table
        $existingAgent = Agent::where('msisdn', $customer->msisdn)->first();

        // If the agent exists, show message that the user is already an agent
        if ($existingAgent) {
            return redirect()->route('admin_dashboard.agents')->with('error', 'User is already an agent.');
        } else {
            // If the agent doesn't exist, create a new agent
            $agent = new Agent();
			$agent->agent_name = $request->agent_name; // Assuming agent_name is provided
			$agent->merchant_id = $request->merchant_id; // Merchant associated with the agent
			$agent->branch_id = $request->branch_id;

			// Retrieve the branch_name from the MerchantBranch model
			$branch = MerchantBranch::find($request->branch_id);
			$agent->branch_name = $branch ? $branch->branch_name : null; // Ensure it exists

			// Retrieve the merchant_name from the Merchant model
			$merchant = Merchant::find($request->merchant_id);
			$agent->merchant_name = $merchant ? $merchant->merchant_name : null; // Ensure it exists

			// Generate a unique 5-digit agent code // This do...while loop keeps generating a new code until a unique one is found.
            do {
                $agent_code = (string) rand(10000, 99999);
            } while (\App\Models\Agent::where('agent_code', $agent_code)->exists());

            // Assign values to the new agent
            $agent->msisdn = $request->msisdn;
            $agent->status = 'active';
            $agent->agent_code = $agent_code;
            $agent->save();


            // Optionally: Create a user account or perform other actions here
            // Example: Create user associated with this agent
            // If you want to create a User for the agent, hash the password and save it
            
            // Return a successful response
            return redirect()->route('admin_dashboard.agents')->with('success', 'Agent created successfully.');            
        }
    } else {
        return redirect()->route('admin_dashboard.agents')->with('error', 'User is not an agent.');
    }

    // Redirect or return response if necessary
    // return redirect()->route('agents.index')->with('success', 'Agent registered successfully.');
}


public function merchant_update(Request $request, $id)
{
    try {
        $merchant = Merchant::findOrFail($id);

        // Log incoming request
        \Log::info('Updating merchant with ID: ' . $id, $request->all());

        // Optionally, validate the request
        $validated = $request->validate([
		    'merchant_name'    => 'required|string|max:255',
		    'msisdn'           => 'required|numeric|digits_between:10,15|unique:merchants,msisdn,' . $merchant->id,
		    'email'            => 'required|email|max:255|unique:merchants,email,' . $merchant->id, 
		    'address'          => 'required|string|max:255',
		    'account_number'   => 'required|string|max:50',
		    'category_id'      => 'required|exists:voucher_categories,id',
		    'ussd_display'  => 'required|in:yes,no',
		    'status'           => 'required|in:active,inactive',
		]);

		$ranking = $request->merchant_ranking;



		if (in_array($ranking, ['1', '2', '3', '4', '5', '6', '7', '8'])) {
		    // Check if another merchant with the same ranking exists for the same category_id
		    $exists = Merchant::where('ranking', $ranking)
		                    ->where('category_id', $merchant->category_id) // Check same category
		                    ->where('id', '!=', $merchant->id) // Exclude current merchant
		                    ->exists();
		    
		    if ($exists) {
		        return back()->withInput()->withErrors(['merchant_ranking' => 'The selected ranking is already taken by another Merchant in the same category.']);
		    }
		}



		$validated['ranking'] = $ranking;

        // Add updated_by field
		$validated['edited_by'] = Auth::user()->name ?? 'system'; // Fallback to 'system' if user not logged in

        // Update the merchant with validated data
        $merchant->update($validated);

        // Return a success message as JSON response
        return redirect()->route('dashboard.merchant')->with('success', 'Merchant Updated successfully.');

    } catch (\Exception $e) {
        // Log the error message
        \Log::error('Error updating merchant: ' . $e->getMessage());

        // Return error response in case of failure
        return redirect()->route('dashboard.merchant')->with('error', 'Error in updating merchant:'.$e->getMessage());
    }
}

public function branch_update(Request $request, $id)
{
    try {
        $branch = MerchantBranch::findOrFail($id);

        // Log incoming request
        \Log::info('Updating branch with ID: ' . $id, $request->all());

        // Optionally, validate the request
        $validated = $request->validate([
		    'branch_name'           => 'required|string|max:255',
		    'merchant_id'           => 'required|exists:merchants,id', // Ensure the merchant_id exists in the merchants table
		    'collection_msisdn'     => 'required|numeric|digits_between:9,15',
		    'branch_address'        => 'required|string|max:255',
		    'branch_administrator'  => 'required|string|max:255',
		    'branch_contact'        => 'required|numeric|digits_between:9,15',
		    'status'                => 'required|in:active,inactive',
		]);

        // Add updated_by field
		$validated['edited_by'] = Auth::user()->name ?? 'system'; // Fallback to 'system' if user not logged in

        // Update the merchant with validated data
        $branch->update($validated);

        // Return a success message as JSON response
        //return redirect()->route('dashboard.branches')->with('success', 'Branch Updated successfully.');
        // THIS IS THE FIX
        return redirect('/dashboard/branches')->with('success', 'Branch updated successfully.');

    } catch (\Exception $e) {
        // Log the error message
        \Log::error('Error updating branch: ' . $e->getMessage());

        // Return error response in case of failure
        return redirect()->route('dashboard.branches')->with('error', 'Error in updating branch:'.$e->getMessage());
    }
}



public function agent_update(Request $request, $id)
{
    try {
        $agent = Agent::findOrFail($id);

        // Log incoming request
        \Log::info('Updating Agent with ID: ' . $id, $request->all());

        // Validate the request
        $validated = $request->validate([
            'agent_name'    => 'required|string|max:255',
            'msisdn'        => 'required|numeric|digits_between:10,15|unique:agents,msisdn,' . $agent->id,
            'merchant_id'   => 'required|exists:merchants,id',
            'branch_id' => 'required|exists:merchant_branches,id',
            'status'        => 'required|in:active,inactive',
        ]);

        // Get merchant_name safely
        $merchant = Merchant::findOrFail($request->merchant_id);
        $validated['merchant_name'] = $merchant->merchant_name;

        // Update the agent with validated data (not merchant!)
        $agent->update($validated);

        //return redirect()->route('dashboard.agent')->with('success', 'Agent updated successfully.');
        return redirect('/dashboard/agents')->with('success', 'Agent updated successfully.');

    } catch (\Exception $e) {
        \Log::error('Error updating agent: ' . $e->getMessage());
        //return redirect()->route('dashboard.agent')->with('error', 'Error in updating agent: ' . $e->getMessage());
        return redirect('/dashboard/agents')->with('error', 'Error in updating agent: ' . $e->getMessage());
    }
}




public function merchant_destroy($id)
{
    $merchant = Merchant::findOrFail($id);
	$merchant->status = 'deleted';
	$merchant->deleted_by = Auth::user()->name;
	$merchant->save();

    return response()->json(['message' => 'Merchant deactivated successfully!']);
}



public function customers()
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchants
    $data['customers'] = Customer::whereIn('status', ['active', 'inactive'])
        ->where('user_type', 'customer')
        ->orderBy('created_at', 'desc') // NEWEST FIRST
        ->get();

    
    // Fetch merchants
    $data['customers_deleted'] = Customer::where('status', '!=', 'active')->get();    

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')
    ->with('merchants')
    ->get();


    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.customers", $data);
}





public function vouchers()
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchants
    $data['voucher_txns'] = CustomerVoucher::whereNotNull('status')
        ->orderBy('created_at', 'desc') // NEWEST FIRST
        ->get();

    
    // Fetch merchants
    $data['customers_deleted'] = Customer::where('status', '!=', 'active')->get();    

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')
    ->with('merchants')
    ->get();


    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.vouchers", $data);
}



public function customer_redemptions()
{
    $merchant = Merchant::find(session('merchant_id'));

    if (!$merchant) {
        return redirect()->route('clientlogin')->withErrors(['error' => 'Unauthorized access']);
    }

    $data = [];
    $data['merchant'] = $merchant;

    // For regular recent transactions table
    /*
    $data['recent_transactions'] = VoucherRedemption::where('merchant_id', $merchant->id)
        ->limit(10)
        ->orderBy('created_at', 'desc')
        ->get();
        */

        $data['recent_transactions'] = VoucherRedemption::where('merchant_id', $merchant->id)
        ->orderBy('created_at', 'desc')
        ->limit(10)
        ->get()
        ->map(function ($txn) {
            $customer = CustomerVoucher::where('voucher_code', $txn->voucher_code)->first();
            $txn->customer_name = $customer ? $customer->customer_name : 'N/A';
            return $txn;
        });


        $data['redemption_by_agent'] = VoucherRedemption::where('merchant_id', $merchant->id)
        ->orderBy('created_at', 'desc')
        ->get()
        ->groupBy('agent_name')
        ->map(function ($group) {
            return $group->map(function ($txn) {
                $codePrefix = substr($txn->voucher_code, 0, 6); // In case you need to trim
                $customer = CustomerVoucher::where('voucher_code', 'like', $codePrefix . '%')->first();
                $txn->customer_name = $customer ? $customer->customer_name : 'N/A';
                return $txn;
            });
        });

    return view("admin_dashboard.customer_redemptions", $data);
}




public function customer_branches()
{
    $merchant = Merchant::find(session('merchant_id'));

    if (!$merchant) {
        return redirect()->route('clientlogin')->withErrors(['error' => 'Unauthorized access']);
    }

    $data = [];
    $data['merchant'] = $merchant;

    // For regular recent transactions table
    $data['customer_branches'] = MerchantBranch::where('merchant_id', $merchant->id)
        ->limit(10)
        ->orderBy('created_at', 'desc')
        ->get();
   

    return view("admin_dashboard.customer_branches", $data);
}



public function customer_agents()
{
    $merchant = Merchant::find(session('merchant_id'));

    if (!$merchant) {
        return redirect()->route('clientlogin')->withErrors(['error' => 'Unauthorized access']);
    }

    $data = [];
    $data['merchant'] = $merchant;

    // For regular recent transactions table
    $data['customer_agents'] = Agent::where('merchant_id', $merchant->id)
        ->limit(10)
        ->orderBy('created_at', 'desc')
        ->get();
   

    return view("admin_dashboard.customer_agents", $data);
}



public function merchants()
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchants
    $data['merchants'] = Merchant::whereIn('status', ['active', 'inactive'])->get();
    
    // Fetch merchants
    $data['merchants_deleted'] = Merchant::where('status', '!=', 'active')->get();    

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')
    ->with('merchants')
    ->get();


    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.merchants", $data);
}


public function deletemerchant(Request $request)
{
    $merchant = Merchant::findOrFail($request->merchant_id);

    // Option 1: Soft delete (recommended)
    $merchant->status = 'deleted';
    $merchant->save();

    // Option 2: Hard delete
    // $merchant->delete();

    return redirect()->back()->with('success', 'Merchant deleted successfully.');
}


public function deleteBranch($id)
{
    $branch = Branch::findOrFail($id);
    $branch->delete(); // or soft delete
    return redirect()->back()->with('success', 'Branch deleted successfully.');
}


public function deleteAgent($id)
{
    $agent = Agent::findOrFail($id);
    $agent->delete();
    return redirect()->back()->with('success', 'Agent deleted successfully!');
}




public function reports(Carbon $now)
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchants
    $data['merchants'] = Merchant::whereIn('status', ['active', 'inactive'])->get();
    
    // Fetch merchants
    $data['merchants_deleted'] = Merchant::where('status', '!=', 'active')->get();    

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')
    ->with('merchants')
    ->get();

    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

    $data['expired_vouchers'] = CustomerVoucher::whereDate('voucher_expiry_date', '<', $now->toDateString())
            ->where('status', 'active')
            ->where('current_state', 'active')
            ->get(); // Captures vouchers where voucher_expiry_date < today's date without timestamp conversion issues.


    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::orderBy('trans_date', 'desc')->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.reports", $data);
}


public function add_merchant()
{
    $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchants
    $data['merchants'] = Merchant::where('status', 'active')->get();

    // Fetch merchants
    $data['merchants_deleted'] = Merchant::where('status', '!=', 'active')->get();

    // Fetch merchants
    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')->get();

    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.add_merchant", $data);
}



public function editMerchant(Request $request) {
    $merchantId = $request->merchant_id;
    // Logic for editing the merchant

     $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchant
    $data['merchant'] = Merchant::find($merchantId);

    // Fetch merchants
    $data['merchants_deleted'] = Merchant::where('status', '!=', 'active')->get();

    // Fetch merchants
    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')->get();

    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.editmerchant", $data);
}



public function editAgent(Request $request) {
    $agentId = $request->agent_id;
    // Logic for editing the merchant

     $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch Agent
    $data['agent'] = Agent::find($agentId);

    // Fetch merchant
    $data['merchants'] = Merchant::where('status','active')->get();

    // Fetch branches
    $data['branches'] = MerchantBranch::where('status','active')->get();

    // Fetch merchants
    $data['merchants_deleted'] = Merchant::where('status', '!=', 'active')->get();

    // Fetch merchants
    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

    // Fetch all active voucher categories
    $data['voucher_category'] = VoucherCategory::where('status', 'active')->get();

    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.editagent", $data);
}






public function editBranch(Request $request) {
    $branchId = $request->branch_id;
    // Logic for editing the merchant

     $user = auth()->user();
    $user_type = $user->user_type;
    $data = [];

    // Fetch merchant
    $data['branch'] = MerchantBranch::find($branchId); 

    // Fetch merchant
    $data['merchants'] = Merchant::where('status','active')->get();    

    if ($user_type == 'customer') {
        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
            ->limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
    } else {
        $data['recent_transactions'] = Transaction::limit(10)
            ->orderBy('trans_date', 'desc')
            ->get();
        $data['total_customer'] = Member::count();
    }

    return view("admin_dashboard.editbranch", $data);
}







	public function agents()
	{
	    $user = auth()->user();
	    $user_type = $user->user_type;
	    $data = [];

	    // Fetch merchants
	    $data['agents'] = Agent::all();

	    // Fetch merchants
	    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

	    // Fetch all active voucher categories
	    $data['branches'] = MerchantBranch::where('status', 'active')->get();

	    $data['merchants'] = Merchant::where('status', 'active')->get();


	    if ($user_type == 'customer') {
	        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
	            ->limit(10)
	            ->orderBy('trans_date', 'desc')
	            ->get();
	        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
	    } else {
	        $data['recent_transactions'] = Transaction::limit(10)
	            ->orderBy('trans_date', 'desc')
	            ->get();
	        $data['total_customer'] = Member::count();
	    }

	    return view("admin_dashboard.agents", $data);
	}



	// In your controller

public function getBranchesByMerchant($merchantId)
{
    $branches = MerchantBranch::where('merchant_id', $merchantId)
                              ->where('status', 'active')
                              ->get(['id', 'branch_name']); // Return only needed columns

    return response()->json($branches);
}





	public function branches()
	{
	    $user = auth()->user();
	    $user_type = $user->user_type;
	    $data = [];

	    // Fetch merchants
	    $data['branches'] = MerchantBranch::whereIn('status', ['active', 'inactive'])->get();

	    // Fetch merchants
	    $data['coupon_transactions'] = CustomerVoucher::orderBy('created_at', 'desc')->get();

	    // Fetch all active voucher categories
	    $data['merchants'] = Merchant::where('status', 'active')->get();

	    if ($user_type == 'customer') {
	        $data['recent_transactions'] = Transaction::where('member_id', $user->member->id)
	            ->limit(10)
	            ->orderBy('trans_date', 'desc')
	            ->get();
	        $data['loans'] = Loan::where('status', 1)->where('borrower_id', $user->member->id)->get();
	    } else {
	        $data['recent_transactions'] = Transaction::limit(10)
	            ->orderBy('trans_date', 'desc')
	            ->get();
	        $data['total_customer'] = Member::count();
	    }

	    return view("admin_dashboard.branches", $data);
	}




	public function total_customer_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function deposit_requests_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function withdraw_requests_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function loan_requests_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function expense_overview_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function deposit_withdraw_analytics() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function recent_transaction_widget() {
		// Use for Permission Only
		return redirect()->route('dashboard.index');
	}

	public function json_expense_by_category() {
		$transactions = Expense::selectRaw('expense_category_id, IFNULL(SUM(amount), 0) as amount')
			->with('expense_category')
			->whereRaw('MONTH(expense_date) = ?', date('m'))
			->whereRaw('YEAR(expense_date) = ?', date('Y'))
			->groupBy('expense_category_id')
			->get();
		$category = array();
		$colors = array();
		$amounts = array();
		$data = array();

		foreach ($transactions as $transaction) {
			array_push($category, $transaction->expense_category->name);
			array_push($colors, $transaction->expense_category->color);
			array_push($amounts, (double) $transaction->amount);
		}

		echo json_encode(array('amounts' => $amounts, 'category' => $category, 'colors' => $colors));

	}

	public function json_deposit_withdraw_analytics($currency_id) {
		$months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
		$transactions = Transaction::whereHas('account.savings_type', function (Builder $query) use ($currency_id) {
			$query->where('currency_id', $currency_id);
		})
			->selectRaw('MONTH(trans_date) as td, type, IFNULL(SUM(amount), 0) as amount')
			->whereRaw("(type = 'Deposit' OR type = 'Withdraw') AND status = 2")
			->whereRaw('YEAR(trans_date) = ?', date('Y'))
			->groupBy('td', 'type')
			->get();

		$deposit = array();
		$withdraw = array();

		foreach ($transactions as $transaction) {
			if ($transaction->type == 'Deposit') {
				$deposit[$transaction->td] = $transaction->amount;
			} else if ($transaction->type == 'Withdraw') {
				$withdraw[$transaction->td] = $transaction->amount;
			}
		}

		echo json_encode(array('month' => $months, 'deposit' => $deposit, 'withdraw' => $withdraw));
	}
}
