<?php

use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;

use App\{Event, Setting, User, Payment, PaymentMethod, Sale, Organization, EventType};
use App\{MemberType, Show, TicketType, Member};
use Illuminate\Support\Facades\{Auth, Storage, Route, Validator, Hash, Mail};
use Illuminate\Support\Carbon;
use App\Product;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

/*Route::get('events', function() {
  // Get today's date for the query that will show today's events
  $today = Date::now('America/Chicago')->addMinutes(-30)->toDateTimeString();
  $events = Event::where('start','>=', $today)
              ->where('start','<=', Date::now('America/Chicago')->endOfDay())
              ->orderBy('start', 'desc')
              ->get();
  $eventsArray = [];
  foreach ($events as $event) {
    $eventsArray = array_prepend($eventsArray, [
      'id'       => $event->id,
      'type'     => $event->type->name,
      'start'    => $event->start,
      'end'      => $event->end,
      'seats'    => $event->seats - App\Ticket::where('event_id', $event->id)->count(),
      'show'     => [
        'name'  => $event->show->name,
        'type'  => $event->show->category->name,
        'cover' => $event->show->cover
        ],
      'allowedTickets' => $event->type->allowedTickets,
    ]);
  }
  return $eventsArray;
});*/

// New Calendar Routes
Route::prefix("v2")->group(function () {

    // Calendar Events
    Route::get("/calendar/events", function (Request $request) {
        return Event::where([
            ['start', '>=', $request->start],
            ['end', '<=', $request->end]
        ])
        ->with(['type', 'sales'])
        ->get()
        ->map(function ($item) {
            $showName = $item->show->name;

            $saleCount = $item->sales->count() == 1
            ? '(' . $item->sales->count() . ' sale)'
            : '(' . $item->sales->count() . ' sales)';

            return [
            'start' => $item->start->toIso8601String(),
            'end' => $item->end->toIso8601String(),
            'title' => "#$item->id $showName $saleCount",
            'color' => $item->type->color
            ];
        })->values();
    });

    // Calendar Sales
    Route::get("/calendar/sales", function () {
        return [];
    });

    Route::get("/settings", function () {
        $convenienceFee = Product::where(['name' => 'Convenience Fee', 'active' => true])->first();

        $member_types_have_products = false;

        $membershipProductType = \App\ProductType::where('name', 'Membership')->first();

        if ($membershipProductType != null) {
            $products = Product::where('type_id', $membershipProductType->id)->get();

            $memberTypes = MemberType::all();

            foreach ($memberTypes as $memberType) {
                if ($products->where('description', $memberType->name)->count() > 0)
                    break;

                $member_types_have_products = true;
            }
        }

        return [
            'convenience_fee' => $convenienceFee->price ?? 0,
            'has_stripe_payment_method' => PaymentMethod::where(['name' => 'stripe', 'type' => 'other'])->exists(),
            'member_types_have_products' => $member_types_have_products,
            'sale_tax_rate' => 8.25,
            'p' => $membershipProductType
        ];
    });

    // Events
    Route::get("/events", function (Request $request) {

        // TODO: EVENTS 5 MINUTE

        $today = (new DateTimeImmutable())->modify('-5 minutes');

        $events = Event::where([
            ['start', '>=', $request->start ?? $today->format('Y-m-d H:i:s')],
            ['end', '<=', $request->end ?? $today->modify('+7 days')->format('Y-m-d')],
            ['public', true]
        ])->orderBy('start', 'asc')
        ->with(['type', 'show'])
        ->get();

        if ($request->has('groupBy') && $request->groupBy == 'date') {
            return $events->groupBy(function ($item, $key) {
                return $item->start->format('Y-m-d');
            })->map(function ($events, $date) {
                return [
                    'date' => $date,
                    'events' => $events
                ];
            })->values();
        }

        return $events;
    });

    Route::get("/events/{id}", function (int $id) {
       return Event::where('id', $id)
        ->with(['type.allowedTickets', 'show'])
        ->first();
    });

    Route::get("/ticket-types", function (Request $request) {
        $query = [];

        if ($request->has('active')) $query['active'] = $request->get('active');

        if ($request->has('public')) $query['public'] = $request->get('public');

        return TicketType::where($query)->get();
    });

    Route::get("/member-types", function () {
       return MemberType::where('id', '>', 1)->get();
    });

    Route::get("/member-types/{id}", function (int $id) {
       if ($id <= 1) return response('', 404);

       return MemberType::find($id);
    });

    Route::get("/event-types", function () {
       return EventType::where('public', true)->get();
    });

    Route::get("/event-types/{id}", function (int $id) {
        if ($id === 1) return response('', 404);

        $eventType = EventType::find($id);

        if ($eventType == null) return response('', 404);

        return $eventType;
    });

    Route::get("/payment-methods", function () {
        return PaymentMethod::all();
    });

    Route::get("/products", function() {
        return Product::with(['type'])->get();
    });

    Route::post("/signup", function (Request $request) {

        $request->validate([
           'email' => 'required|string|email|max:127|unique:users',
        ]);

        $token = str_random(64);
        $email = $request->email;

        DB::table('password_resets')
            ->insert([
                'email' => $email,
                'token' => Hash::make($token),
                'created_at' => new \DateTime()
        ]);

        // Check if email already exists

        $id = DB::table('users')->insertGetId([
            'firstname'       => $request->firstName,
            'lastname'        => $request->lastName,
            'email'           => $email,
            'password'        => bcrypt($request->password),
            'role_id'         => 7,
            'organization_id' => 1,
            'type'            => 'individual',
            'membership_id'   => 1,
            'phone'           => $request->phone,
            'active'          => false,
            'staff'           => false,
            'creator_id'      => 0,
            'created_at'      => new \DateTime(),
        ]);

        // TODO: UPDATE URL BELOW TO FRONTEND URL
        Mail::send([], [], function ($message) use ($token, $email) {
            $message->to($email)
                ->subject('Activate your Mayborn Science Theater account')
                ->setBody('
                    <h2>Activate your Mayborn Science Theater account</h2>
                    <p>Click the link below to activate your account:</p>
                    <a href="'. env("FRONTEND_URL", 'http://localhost:4000') .'/activate/' . $token .'" target="_blank">Activate Account</a>
                ', "text/html");
        });

        return response('', 200);
    });

    Route::get('/activate/{token}', function (string $token, Request $request) {
        $items = DB::table('password_resets')
            ->where('created_at', '>=', Carbon::now()->subMinutes(5))
            ->get();

        if (count($items) <= 0) return response('', 400);

        // TODO: ALLOW ONLY ONE RESET PER CODE

        foreach ($items as $item) {
            if (Hash::check($token, $item->token)) {
                DB::table('password_resets')
                    ->where('token', $item->token)
                    ->update(['created_at' => Carbon::now()->subMinutes(5)]);

                User::where('email', $item->email)
                    ->first()
                    ->update([
                        'active' => true
                    ]);

                return response('', 200);
            }
        }

        return response('', 422);
    });

    Route::post("/signin", function (Request $request) {
        if (Auth::attempt(['email' => $request->email, 'password' => $request->password])) {
            // TODO: ACTIVE ONLY
            $user = User::with(['role', 'membership.type', 'organization'])
                ->where([
                'email' => $request->email,
                'active' => 1
            ])
            ->first();

            return response()->json([
                'id' => $user->id,
                'firstName' => $user->firstname,
                'lastName' => $user->lastname,
                'email' => $user->email,
                'active' => $user->active,
                'membership' => $user->membership
            ]);
        };

        return response('', 401);
    });

    Route::get("/sales", function (Request $request) {
        return Sale::with(['memos.author'])
            ->whereIn('status', explode(',', $request->status ?? 'open'))
            ->where('source', explode(',', $request->source ?? 'website'))
            ->orderBy('id', 'des')
            ->get();
    });

    Route::post("/sales/{sale}/payments", function (Sale $sale, Request $request) {
        if ($sale == null) return response('', 404);

        if ($sale->balance == 0 || $sale->status == "complete") {
            return [
                'data' => [ 'sale_id' => $sale->id ]
            ];
        }

        $method = PaymentMethod::find($request->payment_method_id);

        if (!$method) return response('', 400);

        $sale->payments()->create([
           'cashier_id' => 1,
           'payment_method_id' => $method->id,
           'tendered' => $request->tendered,
           'total' => $sale->total,
           'change_due' => 0,
           'reference' => $request->reference,
           'source' => 'website',
        ]);

        // TODO: DO NOT CLOSE SALE IF BALANCE IS GREATER THAN 00
        if ($sale->total == $request->tendered) {
            $sale->status = "complete";
            $sale->save();
        } else {
            $sale->memos()->create([
               'author_id' => 1,
               'message' => "Sale wasn't close because sale balance was not 0. $$request->tendered was passed as tendered via stripe."
            ]);

            return response('', 400);
        }

        if ($sale->products()->count() > 0 && $sale->products()->where('name', 'LIKE', '%embership%')->count() > 0) {
            $name = explode(" (", $sale->products()->first()->name)[0];

            $memberType = MemberType::where('name', $name)->first();

            $member = Member::create([
                'member_type_id' => $memberType->id,
                'creator_id' => 1,
                'primary_id' => $sale->customer_id, // TODO: HOW WILL WE HANDLE PEOPLE BUYING MEMBERSHIPS FOR OTHERS?
                'start' => new \DateTime(),
                'end' => (new \DateTime())
                    ->modify('+' . $memberType->duration . ' days')
                    ->setTime(23, 59, 59)
                ]);

            $sale->memos()->create([
                'author_id' => 1,
                'message' => "Membership #{$member->id} created successfully."
            ]);

            User::where('id', $sale->customer_id) // TODO: HOW WILL WE HANDLE PEOPLE BUYING MEMBERSHIPS FOR OTHERS?
                ->update([
                   'role_id' => 5, // MEMBER ROLE
                   'membership_id' => $member->id,
                ]);

            $sale->status = "complete";

        } else if ($sale->tickets->count() > 0) {

            $ticket_count = $sale->tickets->count();

            $sale->memos()->create([
                'author_id' => 1,
                'message' => $ticket_count . ' ' . $ticket_count == 1 ? ' ticket ' : ' tickets ' . 'purchased successfully'
            ]);

            $sale->status = 'confirmed';
        }

        $sale->save();

        return [
            'data' => [ 'sale_id' => $sale->id ]
        ];
    });

    Route::get("/account/{id}", function (int $id) {
       return User::with(['role', 'membership.type', 'organization'])->find($id);
    });

    Route::put("/account/{id}/update", function (int $id, Request $request) {
        // Validate
        DB::table('users')
            ->where('id', $id)
            ->update([
                'password' => bcrypt($request->password),
                'updated_at' => new \DateTime()
        ]);
    });

    Route::get("/account/{id}/sales", function (int $id, Request $request) {
        if ($id <= 1) return response('', 404);

        $sales = Sale::with(['memos', 'payments', 'tickets'])
            ->where('customer_id', $id);

        if ($request->has('status'))
            $sales = $sales->whereIn('status', explode(',', $request->status));

        return $sales->orderBy('id', 'desc')
            ->get();
    });

    Route::post("/account/{id}/sales", function (int $id, Request $request){
        $customer = User::find($id);

        if (!$customer->active) return response('', 422);

        //$ticketTypeIds = [];

        //$ticketTypeIds = array_unique($ticketTypeIds);

        //$ticketTypes = TicketType::whereIn('id', $ticketTypeIds)->get();

        $ticketTypes = TicketType::all();

        $saleProducts = Product::whereIn('id', array_unique(array_column($request->get('products'), 'id')))
            ->orWhere('name', 'Convenience Fee')
            ->get();

        $sale = new Sale;

        $sale->creator_id = 1;
        $sale->organization_id = 1;
        $sale->customer_id = $customer->id;
        $sale->status = "open";
        $sale->taxable = true; // TODO: READ FROM USER/ORGANIZATION
        $sale->source = "website";
        $sale->refund = false;
        $sale->sell_to_organization = false;

        $sale->tax = 0;
        $sale->subtotal = 0;

        $tickets = [];
        $products = [];

        // TODO: HANDLE NULLS
        foreach ($request->get('tickets') as $item) {
            foreach ($item['tickets'] as $ticket) {
                $ticketType = $ticketTypes->where('id', $ticket['type']['id'])->first();

                $sale->subtotal += $ticketType->price * $ticket['quantity'];

                for ($i = 0; $i < $ticket['quantity']; $i++) {
                    $newTicket = new \App\Ticket;

                    $newTicket->ticket_type_id = $ticket['type']['id'];
                    $newTicket->event_id = $item['event']['id'];
                    $newTicket->customer_id = $customer->id;
                    $newTicket->cashier_id = 1;
                    $newTicket->organization_id = 1; // TODO: HANDLE IF FIELD TRIP

                    $tickets[] = $newTicket;

                    $sale->tax += round($ticketType->price * 0.0825, 2);
                }
            }
        }

        foreach ($request->get('products') as $product) {
            $newProduct = $saleProducts->where('id', $product['id'])->first();

            $sale->subtotal += $newProduct->price * $product['quantity'];

            for ($i = 0; $i < $product['quantity']; $i++) {
                $products[] = $newProduct->id;

                $sale->tax += round($newProduct->price * 0.0825, 2);
            }
        }

        // TODO: HANDLE SALE WITH MEMBERSHIPS (AND THEIR RESPECTIVE PRODUCTS)

        // TODO: HANDLE SALE OF MEMBER TICKETS

        // $convenienceFee = $products->where('name', 'Convenience Fee')->first();

        // if ($convenienceFee != null && $convenienceFee->price > 0) {
        //     $sale->subtotal += $products->where('name', 'Convenience Fee')->first()->price;
        // }

        // $sale->tax = $sale->taxable ? round(0.0825 * $sale->subtotal, 2) : 0;
        $sale->total = $sale->subtotal + $sale->tax;

        if ($sale->subtotal == 0) $sale->status = "confirmed";

        $sale->save();

        $sale->events()->attach(array_unique(array_column(array_column($request->get('tickets'), 'event'), 'id')));

        $sale->tickets()->saveMany($tickets);

        $sale->products()->attach($products);

        $sale->memo()->create([
            'author_id' => 1,
            'message' => 'Created by customer from the website.'
        ]);

        if ($request->has('CHECKOUT_SESSION_ID')) {
            $sale->memo()->create([
                'author_id' => 1,
                'message' => $request->get('CHECKOUT_SESSION_ID')
            ]);
        }

        return response()->json(['data' => $sale], 201);
        //return array_unique(array_column(array_column($request->get('tickets'), 'event'), 'id'));
    });

    Route::get("/account/{id}/sales/{saleId}", function (int $id, int $saleId) {
       $sale = Sale::with(["products", "tickets.event.show", 'customer', 'memos.author'])
        ->where('id', $saleId)
        ->first();

      if ($sale->customer_id != $id) return response('', 404);

      return $sale;
    });

    Route::put("/account/{id}/sales/{saleId}", function (int $id, int $saleId, Request $request) {
        $sale = Sale::find($saleId);

        if ($sale->customer_id != $id) return response('', 404);

        $data = [];

        if ($request->has('status')) {
            $data['status'] = $request->status;

            $sale->memos()->create([
                'author_id' => 1,
                'message' => "Sale status set to $request->status by customer."
            ]);
        }

        if (count($data) <= 0) return response('', 200);

        $sale->update($data);

        return response('', 201);
    });

    Route::post("/cart", function (Request $request) {
        $event_ids = array_unique(array_column(array_column($request->get('tickets'), 'event'), 'id'));

        $events = Event::whereIn('id', $event_ids)->get();

        $items = [
            'tickets' => [],
            'products' => []
        ];

        $subtotal = 0;

        foreach ($request->get('tickets') as $item) {
            $event = $events->where('id', $item['event']['id'])->first();

            if ($event == null) continue;

            $items['tickets'][] = [
                'event' => [
                    'id' => $event->id,
                    'start' => $event->start->format('Y-m-d H:i:s'),
                    'seats_available' => $event->seats_available,
                    'show' => [
                      'id' => $event->show->id,
                      'name' => $event->show->name,
                      'type' => $event->show->type,
                      'cover' => $event->show->cover
                    ],
                ],
                'tickets' => $item['tickets']
            ];

            // TODO: GET AND VERIFY TICKET TYPES
            //
            foreach ($item['tickets'] as $ticket) {
                for ($i = 0; $i < $ticket['quantity']; $i++) {
                    $subtotal += $ticket['type']['price'];
                }
            }
        }

        // TODO: HANDLE SALE WITH MEMBERSHIPS (AND THEIR RESPECTIVE PRODUCTS)

        // TODO: HANDLE SALE OF MEMBER TICKETS

        $convenienceFee = Product::where('name', 'Convenience Fee')->first();

        if ($convenienceFee != null && $subtotal > 0) {
            $items['products'][] = [
                  'id' => $convenienceFee->id,
                  'name' => $convenienceFee->name,
                  'price' => $convenienceFee->price,
                  'cover' => $convenienceFee->cover,
                  'quantity' => 1
                ];
        }

        return $items;
    });

    Route::get("/pricing", function () {
       return [
         'tickets' => TicketType::where(['active' => true ])->with(['allowedEvents'])->get(),
         'memberships' => MemberType::where('id', '>', 1)->get(),
       ];
    });
});

Route::get('shows', function (Request $request) {

  $shows = Show::where('id', '!=', 1)->orderBy('name', 'asc')->get();

  $announcements = App\Announcement::where([
    ['public', '1'],
    ['end', '>=', now()->toDateTimeString()]
  ])->get()->toArray();

  return response([
    'data' => $shows,
    'announcements' => $announcements,
  ]);
});

Route::get('shows/{id}', function ($id) {
  $show = Show::find($id);
  return $show;
});

// This API is consumed by /admin/calendar/sales in Full Calendar
Route::get('calendar/sales', function (Request $request) {
  $start = Date::parse($request->start)->startOfDay()->toDateTimeString();
  $end = Date::parse($request->end)->endOfDay()->toDateTimeString();
  $sales = Sale::where([
    ['customer_id',     '!=', 1],
    //['organization_id', '!=', 1],
    ['refund', false],
  ])->get();
  $eventsArray = [];
  foreach ($sales as $sale) {
    $events = $sale->events->where('start', '>=', $start)->where('end', '<', $end)->where('type_id', '!=', 1);
    $customer = ($sale->customer->firstname == $sale->organization->name) ? null : ' - ' . $sale->customer->fullname;
    $organization = ($sale->organization->id == 1) ? null : ' - ' . $sale->organization->name;
    $organization = $sale->sell_to_organization ? $organization : null;
    foreach ($events->unique('id') as $event) {
      $seats = $event->seats - App\Ticket::where('event_id', $event->id)->count();
      $startTime = Date::parse($event->start)->format('i') == "00" ? Date::parse($event->start)->format('g') : Date::parse($event->start)->format('g:i');
      $startTime = Date::parse($event->start)->format('a') == 'am' ? $startTime . 'a' : $startTime . 'p';
      $endTime = Date::parse($event->end)->format('i') == "00" ? Date::parse($event->end)->format('g') : Date::parse($event->end)->format('g:i');
      $endTime = Date::parse($event->end)->format('a') == 'am' ? $endTime . 'a' : $endTime . 'p';
      $title = "$startTime-$endTime | Sale #$sale->id ($sale->status) \n" . $event->show->name .  $organization . $customer;
      $eventsArray = array_prepend($eventsArray, [
        'id'       => $sale->id,
        'type'     => $event->type->name,
        'start'    => Date::parse($event->start)->toDateTimeString(),
        'end'      => Date::parse($event->end)->toDateTimeString(),
        'seats'    => $event->seats - App\Ticket::where('event_id', $event->id)->count(),
        'title'    => $title,
        //'url'      => route('admin.events.show', $event),
        'show'     => [
          'name'  => $event->show->name,
          'type'  => $event->show->category->name,
          'cover' => substr($event->show->cover, 0, 4) == 'http' ? $event->show->cover : Storage::url($event->show->cover),
        ],
        'color' => $sale->status == 'canceled' ? 'red' : $event->type->color,
        'backgroundColor' => $sale->status == 'canceled' ? 'red' : $event->type->color,
        'textColor' => 'rgba(255, 255, 255, 0.8)',
      ]);
    }
  }
  return $eventsArray;
});

Route::get('sales', function (Request $request) {
  // Get sales and models
  $sales = Sale::with([
    "organization", "creator", "customer.role", "events", "events.type", "events.show.category",
    "payments", "products", "memos"
  ]);

  if ($request->has("id"))
    $sales = $sales->where("id", $request->id);

  if ($request->has("status"))
    $sales = $sales->where("status", $request->status);

  if ($request->has("customer_id"))
    $sales = $sales->where("customer_id", $request->customer_id);

  if ($request->has("organization_id"))
    $sales = $sales->where("organization_id", $request->organization_id);

  if ($request->has("cashier_id"))
    $sales = $sales->where("creator_id", $request->cashier_id);

  $sales = $sales->orderBy($request->orderBy ?? "id", $request->sort ?? "desc");

  $sales = $sales->paginate(4);

  return response($sales);
});

// Route for the new sales interface
Route::post('sales', function (Request $request) {

  $user    = User::find($request->customer);
  // DEFINE THIS WITH A GET REQUEST IN FRONTEND!!!
  $cashier = User::find($request->creator_id ?? 1);

  $sale = new Sale;

  $sale->creator_id           = $cashier->id;
  $sale->organization_id      = $user->organization_id;
  $sale->customer_id          = $user->id;
  $sale->status               = $request->status;
  $sale->taxable              = $request->taxable;
  $sale->subtotal             = (float) $request->subtotal;
  $sale->tax                  = (float) $request->tax;
  $sale->total                = (float) $request->total;
  $sale->refund               = false;
  $sale->source               = "admin";
  $sale->sell_to_organization = $request->sell_to;

  $sale->save();

  $sale->events()->attach($request->events);

  if (isset($request->memo))
    $sale->memo()->create([
      'author_id' => $request->creator_id,
      'message'   => $request->memo,
    ]);

  if (isset($request->payment_method) && ($request->tendered > 0)) {
    $payment = new Payment;

    $payment->cashier_id        = $cashier->id;
    $payment->payment_method_id = $request->payment_method;
    $payment->tendered          = (float) $request->tendered;
    $payment->total             = (float) $request->total;
    $payment->change_due        = (float) $request->change_due;
    $payment->reference         = $request->reference;
    $payment->source            = "admin";

    $sale->payments()->save($payment);

    // Log created payment
  }

  // Mark sale as completed if it has been paid in full
  if ($sale->status != "canceled") {
    if ($sale->payments->sum("tendered") >= $sale->total) {
      $sale->status = "complete";
      $sale->save();
    }
  }

  // Tickets
  $tickets = [];
  // $request->tickets is an array of arrays with objects that
  // contain ticket amount, event, etc.
  foreach ($request->tickets as $ticketsArray) // Looping through all the tickets
  {
    foreach ($ticketsArray as $ticket) // Looping through all the tickets for a particular event
    {
      if ((int) $ticket['amount'] != 0) {
        for ($i = 1; $i <= (int) $ticket['amount']; $i++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $ticket['type']['id'],
            'event_id'        => $ticket['event']['id'], // this is not coming through
            'customer_id'     => $user->id,
            'cashier_id'      => $cashier->id,
            'organization_id' => $user->organization_id,
          ]);
        }
      }
    }
  }

  $sale->tickets()->createMany($tickets);

  $products = [];

  foreach ($request->products as $product) {
    if ((int) $product['amount'] > 0) {
      // Add product quantities
      for ($i = 1; $i <= $product['amount']; $i++)
        array_push($products, $product['id']);
    }
  }

  $sale->products()->attach($products);
  //
  // Attaching grades if they exist

  if (isset($request->grades))
    if (count($request->grades) > 0)
      $sale->grades()->attach($request->grades);

  // Attaching an array of events to an organization
  $sale->organization->events()->attach(array_column($request->events, "id"));

  return response([
    "message" => "Sale #$sale->id created successfully!",
    "data"    => $sale,
  ]);
});

// Route for the new sales interface
Route::post('sales/{id}', function (Request $request, $id) {

  $sale = Sale::find($id);

  $user    = User::find($request->customer);
  $cashier = User::find($request->creator_id);

  $sale->organization_id      = $user->organization_id;
  $sale->customer_id          = $user->id;
  $sale->status               = $request->status;
  $sale->taxable              = $request->taxable;
  $sale->subtotal             = (float) $request->subtotal;
  $sale->tax                  = (float) $request->tax;
  $sale->total                = (float) $request->total;
  $sale->refund               = false;
  $sale->source               = "admin";
  $sale->sell_to_organization = $request->sell_to;

  $sale->save();

  // Remove current existing events from sale...
  $sale->events()->detach();
  // ...and replace them with the new events
  $sale->events()->attach($request->events);

  if (isset($request->memo))
    $sale->memo()->create([
      'author_id' => $request->creator_id,
      'message'   => $request->memo,
    ]);

  if (isset($request->payment_method) && ($request->tendered > 0)) {
    $payment = new Payment;

    $payment->cashier_id        = $cashier->id;
    $payment->payment_method_id = $request->payment_method;
    $payment->tendered          = (float) $request->tendered;
    $payment->total             = (float) $request->total;
    $payment->change_due        = (float) $request->change_due;
    $payment->reference         = $request->reference;
    $payment->source            = "admin";

    $sale->payments()->save($payment);

    // Log created payment
  }

  // Partial refunds
  if ((float) $request->balance < 0) {
    $partial_refund = new Payment;
    $partial_refund->cashier_id        = $cashier->id;
    $partial_refund->payment_method_id = $sale->payments->last()->payment_method_id;
    $partial_refund->tendered          = (float) $request->balance;
    $partial_refund->total             = (float) $request->balance;
    $partial_refund->change_due        = 0;
    $partial_refund->reference         = $sale->payments->last()->reference;
    $partial_refund->source            = "admin";

    $sale->payments()->save($partial_refund);
  }

  // Mark sale as completed if it has been paid in full
  if ($sale->status != "canceled") {
    if ($sale->payments->sum("tendered") >= $sale->total) {
      $sale->status = "complete";
      $sale->save();
    }
  }


  // Detach and delete tickets
  //$sale->tickets()->detach();
  $sale->tickets()->delete();

  // Tickets
  $tickets = [];
  // $request->tickets is an array of arrays with objects that
  // contain ticket amount, event, etc.
  foreach ($request->tickets as $ticketsArray) // Looping through all the tickets
  {
    foreach ($ticketsArray as $ticket) // Looping through all the tickets for a particular event
    {
      if ((int) $ticket['amount'] > 0) {
        for ($i = 1; $i <= (int) $ticket['amount']; $i++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $ticket['type']['id'],
            'event_id'        => $ticket['event']['id'], // this is not coming through
            'customer_id'     => $user->id,
            'cashier_id'      => $cashier->id,
            'organization_id' => $user->organization_id,
          ]);
        }
      }
    }
  }

  $sale->tickets()->createMany($tickets);

  // Detach products and attach them. In the future, do this only if they differ
  $sale->products()->detach();

  $products = [];

  foreach ($request->products as $product) {
    if ((int) $product['amount'] > 0) {
      // Add product quantities
      for ($i = 1; $i <= $product['amount']; $i++)
        array_push($products, $product['id']);
    }
  }

  $sale->products()->attach($products);

  // Update grades. In the future, do this only if they differ
  $sale->grades()->detach();

  // Attaching grades if they exist
  if (isset($request->grades))
    if (count($request->grades) > 0)
      $sale->grades()->attach($request->grades);

  // Attaching an array of events to an organization
  $sale->organization->events()->attach($request->events);

  return response([
    "message" => "Sale #$sale->id updated successfully!",
    "data"    => $sale
  ]);
});

// Refund for new sale
Route::post('sales/{id}/refund', function (Request $request, $id) {

  // ONLY DO THIS IF SALE HAS PAYMENTS

  $sale = Sale::find($id);

  $user    = User::find($request->customer);
  $cashier = User::find($request->creator_id);

  $sale->memo()->create([
    "author_id" => $cashier->id,
    "message"   => $request->memo,
  ]);

  $refund = new Payment([
    "cashier_id"        => $cashier->id,
    "payment_method_id" => $sale->payments->first()->payment_method_id,
    "tendered"          => -(float) $sale->payments->sum("total"),
    "total"             => -(float) $sale->payments->sum("total"),
    "change_due"        => 0,
    "source"            => "admin",
    "sale_id"           => $sale->id,
    "refunded"          => false,
  ]);

  $sale->payments()->save($refund);

  $sale->status != "canceled" ? "complete" : "canceled";

  $sale->refund = true;

  $sale->save();

  return response([
    "message" => "Sale #$sale->id refunded succesfully!",
    "data"    => $sale,
  ]);
});

Route::get('calendar-events', function () {
  $today = Date::parse()->format('Y-m-d');
  $todaysEvents = Event::whereDate('start', '>=', $today)->get();
  $todaysEventsIds = [];
  $salesIds = [];

  foreach ($todaysEvents as $todaysEvent) {
    foreach ($todaysEvent->sales as $todaysEventSale) {
      array_push($salesIds, $todaysEventSale->id);
    }
  }

  $salesIds = array_unique($salesIds);

  $salesArray   = [];
  $eventsArray  = [];
  $ticketsArray = [];

  // Get all sales not assigned to walkups
  $sales = Sale::where('customer_id', '!=', 1)->whereIn('id', $salesIds)->get();

  foreach ($sales as $sale) {
    // Get id of today's events based on today's sales
    $eventIds = array_pluck($sale->events, 'id');
    // Get all events that are not "no events"
    $events = Event::where('id', '!=', 1)->whereIn('id', $eventIds)->get();
    foreach ($events as $event) {
      $eventsArray = array_prepend($eventsArray, [
        'id'      => $event->id,
        'start'   => $event->start,
        'end'     => $event->end,
        'seats'   => $event->seats,
        'type'    => $event->type->name,
        'creator' => $event->creator->fullname,
        'show' => [
          'id'       => $event->show->id,
          'name'     => $event->show->name,
          'type'     => $event->show->category->name,
          'duration' => $event->show->duration,
          'cover'    => substr($event->show->cover, 0, 4) == 'http' ? $event->show->cover : Storage::url($event->show->cover),
        ],
      ]);
    }

    // Loop through tickets for this sale, get type and quantity for each type
    $tickets = $sale->tickets->unique('ticket_type_id');
    foreach ($tickets as $ticket) {
      $q = $sale->tickets->where('ticket_type_id', $ticket->type->id)->count();
      $quantity = $sale->events[1]->show_id == 1 ? $q : $q / 2;
      $ticketsArray = array_prepend($ticketsArray, [
        'type'     => $ticket->type->name,
        'price'    => $ticket->type->price,
        'quantity' => $quantity,
      ]);
    }

    $salesArray = array_prepend($salesArray, [
      'id'         => $sale->id,
      'creator'    => $sale->creator->fullname,
      'created_at' => Date::parse($sale->created_at)->toDateTimeString(),
      'start'      => $sale->events[0]->start,
      'status'     => $sale->status,
      'source'     => $sale->source,
      'total'      => $sale->total,
      'memo'       => $sale->memo,
      'customer'   => [
        'name'         => $sale->customer->fullname,
        'organization' => $sale->customer->organization->name,
        'phone'        => $sale->customer->phone,
        'email'        => $sale->customer->email,
      ],
      'events'    => $eventsArray,
      'tickets'   => $ticketsArray,
    ]);
    $eventsArray = [];
    $ticketsArray = [];
  }

  $salesCollect = collect($salesArray);

  $sorted = $salesCollect->sortBy('start');

  $sorted = $sorted->values()->all();

  return $sorted;
});

// This API is consumed by the MODAL that shows event information in /admin/calendar
Route::get('event/{event}', function (Event $event) {
  // BLOCK PRIVATE EVENTS FROM SHOWING ITS DATA FOR UNAUTHORIZED USERS!!!
  // Get all Sales for this event
  $salesArray    = [];
  $ticketsArray  = [];
  $productsArray = [];
  $ticketsSold   = 0;
  //$ticketsSold += App\Ticket::where('event_id', $event->id)->count();
  foreach ($event->sales as $sale) {
    if ($sale->status == 'confirmed' || $sale->status == 'complete')
      $ticketsSold += App\Ticket::where([['event_id', $event->id], ['sale_id', $sale->id]])->count();
    if ($sale->tickets->count() > 1) {
      // Loop through tickets for this sale, get type and quantity for each type
      $tickets = $sale->tickets->where('event_id', $event->id)->unique('ticket_type_id')->all();
      foreach ($tickets as $ticket) {
        $quantity = $sale->tickets->where('ticket_type_id', $ticket->ticket_type_id)->where('event_id', $event->id)->count();
        //$quantity = $sale->events[0]->show_id == 1 ? $q : $q/2;
        $ticketsArray = array_prepend($ticketsArray, [
          'id'       => $ticket->type->id,
          'type'     => $ticket->type->name,
          'price'    => $ticket->type->price,
          'quantity' => $quantity,
        ]);
      }
    }

    // Taking out non-refunded and walkup sales
    if ($sale->customer_id != 1) {
      if (!$sale->refund) {
        foreach ($sale->products->unique('id') as $product) {
          $productsArray = array_prepend($productsArray, [
            'id'       => $product->id,
            'name'     => $product->name,
            'price'    => number_format($product->price, 2),
            'quantity' => $sale->products->where('id', $product->id)->count(),
          ]);
        }
        $salesArray = array_prepend($salesArray, [
          'id' => $sale->id,
          'customer'        => [
            'id'   => $sale->customer_id,
            // check if last name has a space in the end for organization accounts
            'name' => $sale->customer->lastname == null ? $sale->customer->firstname : $sale->customer->fullname,
          ],
          'organization'    => [
            'id'   => $sale->organization_id,
            'name' => $sale->organization->name,
          ],
          'creator' => [
            'id' => $sale->creator_id,
            'name' => $sale->creator->fullname,
          ],
          'total'                => $sale->total,
          'tickets'              => $ticketsArray,
          'products'             => $productsArray,
          'status'               => $sale->status,
          'sell_to_organization' => (bool) $sale->sell_to_organization,
          'created_at'           => Date::parse($sale->created_at)->toDateTimeString(),
          'updated_at'           => Date::parse($sale->updated_at)->toDateTimeString(),
        ]);
      }
    }

    // clear ticket array after we loop through this event
    $ticketsArray  = [];
    $productsArray = [];
  }

  $memos = [];
  $memosArray = [];
  foreach ($event->memos as $memo) {
    $memosArray = array_prepend($memosArray, [
      'id'         => $memo->id,
      'message'    => $memo->message,
      'author'     => [
        'id'   => $memo->author->id,
        'name' => $memo->author->fullname,
        'role' => $memo->author->role->name,
      ],
      'created_at' => Date::parse($memo->created_at)->toDateTimeString(),
      'updated_at' => Date::parse($memo->updated_at)->toDateTimeString(),
    ]);
  }
  $isAllDay = (Date::parse($event->start)->isStartOfDay() && Date::parse($event->end)->isEndOfDay());
  return [
    'id'       => $event->id,
    'type'     => $event->type->name,
    'start'    => Date::parse($event->start)->toIso8601String(),
    'end'      => Date::parse($event->end)->toIso8601String(),
    'capacity' => (int) $event->seats,
    'color'    => $event->type->color,
    'seats'    => $event->seats - App\Ticket::where('event_id', $event->id)->count(),
    //'url'      => '#' . $event->id,
    'creator' => [
      'name' => $event->creator->fullname,
      'role' => $event->creator->role->name,
    ],
    'show'     => [
      'id'          => $event->show->id,
      'name'        => $event->show->name,
      'description' => $event->show->description,
      'type'        => $event->show->category->name,
      'duration'    => $event->show->duration,
      'cover'       => substr($event->show->cover, 0, 4) == 'http' ? $event->show->cover : Storage::url($event->show->cover),
    ],
    'sales'   => $salesArray,
    'tickets_sold' => $ticketsSold,
    'memo'       => $event->memo,
    'created_at' => Date::parse($event->created_at)->toDateTimeString(),
    'updated_at' => Date::parse($event->updated_at)->toDateTimeString(),
    'memos'      => $memosArray,
    'allDay'     => $isAllDay,
    'public'     => (bool) $event->public,
    'shifts'     => $event->shifts->load(['employees', 'positions', 'creator']),
    'allowedTickets' => $event->type->allowedTickets,
  ];
});

// This API is consumed by Full Calendar in /admin/calendar/events
Route::get('/calendar/events', function (Request $request) {
  $start = Date::parse($request->start)->startOfDay()->toDateTimeString();
  $end = Date::parse($request->end)->endOfDay()->addMinute()->toDateTimeString();
  $type = isset($request->type) ? $request->type : null;
  $events = Event::where([
    ['start', '>=', $start],
    ['end', '<=', $end],
  ]);

  $events = $request->has('public')
    ? $events->where('public', (bool) $request->public)
    : $events;

  $events = isset($request->type) ? $events->where('type_id', $request->type)->get() : $events->get();
  $eventsArray = [];
  foreach ($events as $event) {
    $ticketsSold = 0;
    foreach ($event->sales as $sale) {
      // If event is canceled, calculate attendance
      if ($sale->status != 'canceled') {
        // If there's only one event, show number of tickets sold...
        if ($sale->events->count() == 1)
          $ticketsSold += $sale->tickets->count();
        // ...else, divide the number of tickets in the sale by the number of events in the sale
        else
          $ticketsSold += ($sale->tickets->count() / $sale->events->count());
      } else
        $ticketsSold += 0;
      // $ticketsSold += $sale->status != 'canceled' ? $sale->tickets->count() : 0;
    }
    $seats = (int) $event->seats - App\Ticket::where('event_id', $event->id)->count();
    $isAllDay = (Date::parse($event->start)->isStartOfDay() && Date::parse($event->end)->isEndOfDay());
    $startTime = Date::parse($event->start)->format('i') == "00" ? Date::parse($event->start)->format('g') : Date::parse($event->start)->format('g:i');
    $startTime = Date::parse($event->start)->format('a') == 'am' ? $startTime . 'a' : $startTime . 'p';
    $endTime = Date::parse($event->end)->format('i') == "00" ? Date::parse($event->end)->format('g') : Date::parse($event->end)->format('g:i');
    $endTime = Date::parse($event->end)->format('a') == 'am' ? $endTime . 'a' : $endTime . 'p';
    $eventsArray = array_prepend($eventsArray, [
      'id'       => $event->id,
      'type'     => $event->type->name,
      'start'    => $isAllDay ? Date::parse($event->start)->format('Y-m-d') : Date::parse($event->start)->toDateTimeString(),
      'end'      => $isAllDay ? '' : Date::parse($event->end)->toDateTimeString(),
      // Take out tickets from shows that have been canceled!!!
      //'seats'    => $seats, // $event->seats - App\Ticket::where('event_id', $event->id)->count(),
      'seats'    => $event->seats_available,
      'name'     => "{$event->show->name}",
      'title'    => $event->show_id != 1 ? "$startTime-$endTime | Event #$event->id (" . $event->seats_available . " seats left) \n {$event->show->name}"
        : (isset($event->memo)
          ? ($isAllDay ? $event->memo : " $startTime-$endTime | Event #$event->id ($seats seats left) \n $event->memo")
          : $event->type->name),
      //'url'      => '/admin/events/' . $event->id,
      'show'     => [
        'name'        => $event->show->name,
        'type'        => $event->show->category->name,
        'cover'       => substr($event->show->cover, 0, 4) == 'http' ? $event->show->cover : Storage::url($event->show->cover),
        'duration'    => $event->show->duration,
        'description' => $event->show->description,
      ],
      'allowedTickets' => $event->type->allowedTickets,
      'date'            => $start,
      'color'           => $event->type->color,
      'backgroundColor' => $event->type->color,
      'textColor'       => 'rgba(255, 255, 255, 0.8)',
      'public'          => $event->public,
      'allDay'          => $isAllDay,
    ]);
  }
  $eventsCollect = collect($eventsArray);

  $eventsCollect = $eventsCollect->sortBy('start');

  $eventsCollect = $eventsCollect->values()->all();
  return response($eventsCollect);
});

Route::get('staff', function () {
  $staff = User::where('staff', true)->orderBy('firstname', 'asc')->get();
  return $staff;
});

// This URL is consumed in the new Sales interface
Route::get('events', function (Request $request) {
  $start = $request->has('start')
    ? Date::parse($request->start)->startOfDay()
    : now()->startOfDay();

  $end = $request->has('end')
    ? Date::parse($request->end)->endOfDay()
    : Date::parse($request->start)->endOfDay();

  $q = []; // REMOVE THIS COMPLETELY IN BETA

  if ($request->has('start'))  array_push($q, ['start', '>=', $start->toDateTimeString()]);
  array_push($q, ['end', '<=', $end->toDateTimeString()]);
  if ($request->has('type'))   array_push($q, ['type_id', $request->type]);
  if ($request->has('public')) array_push($q, ['public', $request->public]);

  //$type = isSet($request->type) ? $request->type : null;
  $events = Event::where($q)->get();
  $eventsArray = [];
  foreach ($events as $event) {
    $ticketsSold = 0;
    foreach ($event->sales as $sale) {
      $ticketsSold += $sale->status != 'canceled' ? $sale->tickets->count() : 0;
    }
    $seats = (int) $event->seats - App\Ticket::where("event_id", $event->id)->count();
    $isAllDay = (($event->start->isStartOfDay()) && ($event->end->isEndOfDay()));
    $allowedTicketsArray = [];
    foreach ($event->type->allowedTickets->where('public', true) as $allowedTicket) {
      $allowedTicketsArray = array_prepend($allowedTicketsArray, [
        'id' => $allowedTicket->id,
        'name' => $allowedTicket->name,
        'price' => (float) $allowedTicket->price,
      ]);
    }
    $eventsArray = array_prepend($eventsArray, [
      'id'       => $event->id,
      'type'     => $event->type,
      'start'    => $isAllDay ? $event->start->format('Y-m-d') : $event->start->toDateTimeString(),
      'end'      => $isAllDay ? '' : $event->end->toDateTimeString(),
      'capacity' => (int) $event->seats,
      // Take out tickets from shows that have been canceled!!!
      'seats'    => $seats, // $event->seats - App\Ticket::where('event_id', $event->id)->count(),
      'title'    => $event->show_id != 1 ? "{$event->show->name}, $seats seats left"
        : (isset($event->memo) ? $event->memo : $event->type->name),
      //'url'      => '/admin/events/' . $event->id,
      'show'     => [
        'id'          => $event->show->id,
        'name'        => $event->show->name,
        'type'        => $event->show->type,
        'duration'    => (int) $event->show->duration,
        'cover'       => $event->show->cover,
        'description' => $event->show->description,
      ],
      'allowedTickets'  => $allowedTicketsArray,
      'date'            => $start,
      'color'           => $event->type->color,
      'backgroundColor' => $event->type->color,
      'textColor'       => 'rgba(255, 255, 255, 0.8)',
      'public'          => $event->public,
      'allDay'          => $isAllDay,
      'memo'            => $event->memo,
      'memos'           => $event->memos,
    ]);
  }

  /*$announcements = App\Announcement::where([
    ['public', '1'],
    ['end', '>=', now()->toDateTimeString()]
  ])->get()->toArray();*/

  $eventsCollect = collect($eventsArray);

  $eventsCollect = $eventsCollect->sortBy('start');
  $eventsCollect = $eventsCollect->values()->all();

  return response($eventsCollect, 201);
});

// This is the URL for the /events slide show
Route::get('events/{start}/{end}', function ($start, $end) {
  $start = Date::parse($start)->toDateTimeString();
  $end   = Date::parse($end)->toDateTimeString();
  $events = Event::where('start', '>=', $start)->where('end', '<', $end)->where('public', true)->get();
  $eventsArray = [];
  foreach ($events as $event) {
    $seats = $event->seats - App\Ticket::where('event_id', $event->id)->count();
    $eventsArray = array_prepend($eventsArray, [
      'id'       => $event->id,
      'type'     => $event->type->name,
      'color'    => $event->type->color,
      'start'    => $event->start->toDateTimeString(),
      'end'      => $event->end->toDateTimeString(),
      'seats'    => $event->seats - App\Ticket::where('event_id', $event->id)->count(),
      'title'    => "{$event->show->name} - {$event->type->name} - $seats seats left",
      'url'      => '/admin/events/' . $event->id,
      'show'     => [
        'name'        => $event->show->name,
        'type'        => $event->show->category->name,
        'cover'       => substr($event->show->cover, 0, 4) == 'http'
          ? $event->show->cover
          : Storage::url($event->show->cover),
        'description' => $event->show->description,
      ],
      'allowedTickets' => $event->type->allowedTickets->where('in_cashier', true),
      'date' => $start,
      'memo' => $event->memo,
    ]);
  }

  $eventsCollect = collect($eventsArray);

  $eventsCollect = $eventsCollect->sortBy('start');

  $eventsCollect = $eventsCollect->values()->all();

  return $eventsCollect;
});

// This API is consumed on the add members
Route::get('membership-type/{id}', function ($id) {
  $membership_type = \App\MemberType::find($id);

  return [
    'id'              => $membership_type->id,
    'name'            => $membership_type->name,
    'price'           => number_format($membership_type->price, 2, '.', ','),
    'duration'        => (float) $membership_type->duration,
    'max_secondaries' => (int) $membership_type->max_secondaries,
    'secondary_price' => (float) $membership_type->secondary_price,
  ];
});

Route::get('settings', function () {
  $settings = \App\Setting::find(1);
  return response($settings);
});

Route::get('customers', function (Request $request) {
  $customerArray = [];
  $customers = User::where('type', 'individual')->where('id', '!=', $request->primary)->orderBy('firstname', 'asc')->get();
  foreach ($customers as $customer) {
    array_push($customerArray, [
      'id' => $customer->id,
      'name' => $customer->fullname,
      'role' => $customer->role->name,
      'taxable' => (bool) $customer->organization->type->taxable,
      'organization' => [
        'id' => $customer->organization->id,
        'name' => $customer->organization->name,
        'type' => $customer->organization->type->name,
      ],
    ]);
  }

  return $customerArray;
});

Route::get('organizations', function (Request $request) {
  $organizations = Organization::where("id", "!=", 1)->orderBy('name')->with(["type"])->get();
  return response($organizations);
});

Route::post('memos', function (Request $request) {

  $sale = Sale::find($request->sale_id);

  $sale->memo()->create([
    'author_id' => $request->creator_id,
    'message'   => $request->memo,
  ]);

  return response([
    "message" => "Memo successfully added to Sale #$sale->id",
    "data"    => $sale,
  ], 201);
});

// CHANGE THIS TO "SALES" IN THE FUTURE
Route::get('sale/{sale}', function (Sale $sale) {
  $memosArray    = [];
  $eventsArray   = [];
  $productsArray = [];
  $gradesArray   = [];
  $paymentsArray = [];

  foreach ($sale->payments as $payment) {
    $paymentsArray = array_prepend($paymentsArray, [
      'id'         => $payment->id,
      'method'     => $payment->method->name,
      'icon'       => $payment->method->icon,
      'paid'       => (float) ($payment->tendered - $payment->change_due),
      'tendered'   => (float) $payment->tendered,
      'total'      => (float) $payment->total,
      'date'       => Date::parse($payment->created_at)->toDateTimeString(),
      'created_at' => Date::parse($payment->created_at)->toDateTimeString(),
      'cashier'  => [
        'id'   => $payment->cashier->id,
        'name' => $payment->cashier->firstname,
      ],
    ]);
  }

  foreach ($sale->products->unique('id') as $product) {
    $productsArray = array_prepend($productsArray, [
      'id'          => $product->id,
      'type'        => [
        'id'          => $product->type->id,
        'name'        => $product->type->name,
        'description' => $product->type->description,
      ],
      'name'        => $product->name,
      'price'       => (float) $product->price,
      'cover'       => asset($product->cover),
      'quantity'    => $sale->products->where('id', $product->id)->count(),
      'description' => $product->description,
    ]);
  }
  $eventsArray = [];
  foreach ($sale->events as $event) {
    $ticketsArray = [];
    foreach ($event->tickets->unique('ticket_type_id') as $ticket) {
      if ($event->tickets->where('sale_id', $sale->id)->where('ticket_type_id', $ticket->ticket_type_id)->count() > 0)
        $ticketsArray = array_prepend($ticketsArray, [
          'id'          => $ticket->type->id,
          'name'        => $ticket->type->name,
          'event'       => ['id' => $event->id],
          'type'        => ['id' => $ticket->type->id], // THIS IS REPEATED, MY MISTAKE. FIX THIS IN BETA.
          'amount'      => $event->tickets->where('sale_id', $sale->id)->where('ticket_type_id', $ticket->ticket_type_id)->count(),
          'quantity'    => $event->tickets->where('sale_id', $sale->id)->where('ticket_type_id', $ticket->ticket_type_id)->count(),
          'description' => $ticket->type->description,
          'price'       => (float) $ticket->type->price,
          'active'      => (bool) $ticket->type->active,
          'icon'        => 'ticket',
          'in_cashier'  => (bool) $ticket->type->in_cashier,
          'public'      => (bool) $ticket->type->public,
        ]);
    }

    array_push($eventsArray, [
      'id'    => $event->id,
      'start' => Date::parse($event->start)->toDateTimeString(),
      'end'   => Date::parse($event->end)->toDateTimeString(),
      'seats' => (int) $event->seats - $event->tickets->count(),
      'capacity' => (int) $event->seats,
      'type'  => $event->type,
      'color' => $event->type->color,
      'allDay' => (Date::parse($event->start)->isStartOfDay() && Date::parse($event->end)->isEndOfDay()),
      'allowedTickets' => $event->type->allowedTickets,
      'date' => $event->start,
      'public' => $event->public,
      'seats' => $event->seats - $event->tickets->count(),
      'title' => $event->title,
      'show' => [
        'id' => $event->show->id,
        'name'  => $event->show->name,
        'type' => $event->show->type,
        'description' => $event->show->description,
        'duration' => $event->show->duration,
        'cover' => substr($event->show->cover, 0, 4) == 'http' ? $event->show->cover : Storage::url($event->show->cover),
      ],

      'tickets' => $ticketsArray,
    ]);
  }

  foreach ($sale->memos as $memo) {
    $memosArray = array_prepend($memosArray, [
      'id'         => $memo->id,
      'message'    => $memo->message,
      'author'     => [
        'id'   => $memo->author->id,
        'name' => $memo->author->fullname,
        'role' => $memo->author->role->name,
      ],
      'created_at' => Date::parse($memo->created_at)->toDateTimeString(),
      'updated_at' => Date::parse($memo->updated_at)->toDateTimeString(),
    ]);
  }
  return [
    'id'      => $sale->id,
    'refund'  => (bool) $sale->refund,
    'status'  => $sale->status,
    'source'  => $sale->source,
    'memos'   => $memosArray,
    'creator' => [
      'id' => $sale->creator->id,
      'name' => $sale->creator->fullname,
      'role' => $sale->creator->role->name,
    ],
    'customer' => [
      'id'            => $sale->customer->id,
      'name'          => $sale->customer->fullname,
      'membership_id' => $sale->customer->membership_id,
      'role'         => [
        'id'   => $sale->customer->role->id,
        'name' => $sale->customer->role->name,
      ],
      'organization' => [
        'id' => $sale->customer->organization->id,
        'name' => $sale->customer->organization->name,
      ],
      'address'      => "{$sale->customer->address} {$sale->customer->city}, {$sale->customer->state} {$sale->customer->zip}",
      'phone'        => $sale->customer->phone,
      'email'        => $sale->customer->email,
    ],
    'organization' => [
      'id'    => $sale->organization->id,
      'name'  => $sale->organization->name,
      'type'         => $sale->organization->type->name,
      'address'      => "{$sale->organization->address} {$sale->organization->city}, {$sale->organization->state} {$sale->organization->zip}",
      'phone'        => $sale->customer->phone,
      'email'        => $sale->customer->email,
    ],
    'events'               => $eventsArray,
    'grades'               => $sale->grades,
    'products'             => $productsArray,
    'sell_to_organization' => (bool) $sale->sell_to_organization,
    'subtotal'             => (float) $sale->subtotal,
    'tax'                  => (float) $sale->total - $sale->subtotal,
    'total'                => (float) $sale->total,
    'paid'                 => (float) ($sale->payments->sum('tendered') - $sale->payments->sum('change_due')),
    'balance'              => (float) ((($sale->payments->sum('tendered') - $sale->payments->sum('change_due')) - $sale->total) * (-1)),
    'payments'             => $paymentsArray,
    'created_at'           => Date::parse($sale->created_at)->toDateTimeString(),
    'updated_at'           => Date::parse($sale->updated_at)->toDateTimeString(),
    'taxable'              => $sale->taxable,
  ];
});

Route::get('sales/{id}', function ($id) {
  $sale = Sale::find($id)->load([
    "organization", "creator", "customer", "events", "payments",
    "products", "memos"
  ]);
  return response([
    "data" => $sale
  ], 201);
});

Route::get('payment-methods', function () {
  $paymentMethods = PaymentMethod::all();
  return $paymentMethods;
});

Route::get('event-types', function (Request $request) {
  $eventTypes = EventType::where('id', '!=', 1)
    ->orderBy('name', 'asc')
    ->with("allowedTickets");

  $eventTypes = $request->has('public')
    ? $eventTypes->where('public', true)->get()
    : $eventTypes->get();

  return $eventTypes;
});

Route::get("event-types/{id}", function (int $id) {
  $event_type = EventType::find($id);
  return ["data" => $event_type];
});

// This route will return grades
// PUT ALL DATA BEHIND AN OBJECT CALLED DATA!!!
Route::get("grades", function (Request $request) {
  $grades = \App\Grade::all(["id", "name", "description"]);
  return response([
    "data" => $grades
  ]);
});

// This route will return allowed tickets for a particular event type
Route::get("allowedTickets", function (Request $request) {
  $tickets = EventType::find($request->event_type)->allowedTickets;
  $tickets = $tickets->map(function ($ticket) {
    return [
      "id"          => $ticket->id,
      "name"        => $ticket->name,
      "type"        => ["id" => $ticket->id],
      "description" => $ticket->description,
      "price"       => (float) number_format($ticket->price, "2", ".", ","),
      "active"      => (bool) ($ticket->active),
      "in_cashier"  => (bool) $ticket->in_cashier,
      "public"      => (bool) ($ticket->public),
    ];
  });
  return response([
    "data" => $tickets
  ]);
});

// This route will return products
Route::get("products", function (Request $request) {
  $products = Product::all();
  $products = $products->map(function ($product) {
    return [
      "id"          => $product->id,
      "name"        => $product->name,
      "price"       => (float) number_format($product->price, "2", ".", ","),
      "cover"       => asset($product->cover),
      "description" => $product->description,
      "type"        => [
        "id"          => $product->type->id,
        "name"        => $product->type->name,
        "description" => $product->type->description,
      ],
    ];
  });
  return response([
    "data" => $products
  ]);
});

// This route will return available payment options
Route::get("payment-methods", function (Request $request) {
  $payment_methods = PaymentMethod::all(["id", "name", "icon", "description"]);
  return response([
    "data" => $payment_methods
  ]);
});

// This route will return member data
Route::get("membership", function (Request $request) {
  $membership = \App\Member::find($request->id);

  if ($membership != null && ($membership->id != 1)) {
    $secondaries = $membership->secondaries;

    $secondaries = $secondaries->map(function ($secondary) {
      return [
        "id"      => $secondary->id,
        "name"    => $secondary->fullname,
        "email"   => $secondary->email,
        "address" => $secondary->address,
        "city"    => $secondary->city,
        "state"   => $secondary->state,
        "zip"     => $secondary->zip,
        "country" => $secondary->country,
        "phone"   => $secondary->phone,
      ];
    });

    return response([
      "data" => [
        "id"    => $membership->id,
        "type"  => [
          "id"          => $membership->type->id,
          "name"        => $membership->type->name,
          "duration"    => (int) $membership->type->duration,
          "price"       => (float) $membership->price,
          "secondaries" => [
            "free"  => (int) $membership->max_secondaries,
            "price" => (float) $membership->secondary_price,
          ],
        ],
        "start" => $membership->start->toDateTimeString(),
        "end"   => $membership->end->toDateTimeString(),
        "left"  => $membership->end->diffInDays(now()),
        "primary" => [
          "id"      => $membership->primary->id,
          "name"    => $membership->primary->fullname,
          "email"   => $membership->primary->email,
          "address" => $membership->primary->address,
          "city"    => $membership->primary->city,
          "state"   => $membership->primary->state,
          "zip"     => $membership->primary->zip,
          "country" => $membership->primary->country,
          "phone"   => $membership->primary->phone,
        ],
        "secondaries" => $secondaries,
      ]
    ]);
  } else {
    return response([
      "data" => null
    ]);
  }
});

Route::get('user', function (Request $request) {
  return $request->user();
});

Route::get('/user/{user}', function (User $user) {
  return response()->json([
    'id'        => $user->id,
    'firstname' => $user->firstname,
    'lastname'  => $user->lastname,
    'fullname'  => $user->fullname,
  ]);
});

Route::post('new-sale', function (Request $request) {
  // New Sale
  /*$sale = new Sale;

  $sale->creator_id        = Auth::user()->id;
  $sale->organization_id   = User::find($request->sale->customerId)->organization_id;
  $sale->customer_id       = $request->sale->customer_id;
  $sale->status            = "complete";
  $sale->taxable           = User::find($request->sale->customerId)->organization->type->taxable;
  $sale->subtotal          = number_format($request->sale->subtotal, 2);
  $sale->tax               = number_format($request->sale->tax, 2);
  $sale->total             = number_format($request->sale->total, 2);
  $sale->refund            = false;
  $sale->memo              = "";
  //$sale->first_event_id    = $request->first_event_id;
  //$sale->second_event_id   = $request->second_event_id;



  $sale->source            = "cashier";

  //$sale->save();

  //$sale->events()->attach([$request->first_event_id, $request->second_event_id]);


  // New Payment

  // Store tickets in the database

*/

  return response()->json($request);
});

Route::get('events/by-date', function (Request $request) {

  $start = $request->has('start')
    ? Carbon::parse($request->start)->toDateTimeString()
    : now()->subHour()->toDateTimeString();

  $end = $request->has('end')
    ? Carbon::parse($request->end)->endOfDay()->toDateTimeString()
    : now()->endOfDay()->toDateTimeString();

  $dates = Event::where([
    ['start', '>=', $start],
    ['end', '<=', $end]
  ])
    ->orderBy('start', 'asc')
    ->pluck('start')
    ->map(function ($date) {
      return Carbon::parse($date)->toDateString();
    })
    ->unique()
    ->values();

  if ($request->event_type != 'All' || $request->event_type != 'all' || $request->has('event_type'))
    $schedule = [];

  foreach ($dates as $date) {
    $events = Event::whereDate('start', $date)
      ->orderBy('start')
      ->with(['show', 'type']);

    // Public events or both
    $events = $request->has('both')
      ? $events->get()
      : $events->where('public', true)->get();

    $events = $events->load(['type.allowedTickets' => function ($query) {
      $query->where('public', true);
    }]);

    $events = $events->map(function ($event) {
      return [
        'id' => $event->id,
        'start' => $event->start->toIso8601String(),
        'end' => $event->end->toIso8601String(),
        'seats' => [
          'total' => $event->seats,
          'available' => $event->seats_available,
        ],
        'show' => $event->show,
        'memo' => $event->memo,
        'type' => [
          'id' => $event->type->id,
          'name' => $event->type->name,
          'color' => $event->type->color,
          'public' => (bool) $event->type->public,
          'allowed_tickets' => $event->type->allowedTickets,
        ]
      ];
    });

    array_push($schedule, [
      "date"   => Carbon::parse($date)->toIso8601String(),
      "events" => $events,
    ]);
  }

  $announcements = App\Announcement::where([
    ['public', '1'],
    ['end', '>=', now()->toDateTimeString()]
  ])->get()->toArray();

  return response([
    "data" => $schedule,
    "announcements" => $announcements,
  ], 201);
});

Route::post('members/check-primary', 'Api\MemberController@checkPrimary');
Route::post('members/store', 'Api\MemberController@store');

Route::get('membership-types', function () {
  $membership_types = App\MemberType::where('id', '!=', 1)->get();
  return response()->json($membership_types, 201);
});

Route::group(["prefix" => "public"], function () {
  // This route is responsible for returning available events based on the number of seats available
  Route::get("findAvailableEvents", function (Request $request) {
    $date             = Date::parse($request->date)->format("Y-m-d");
    $seats_needed     = (int) $request->seats;
    $available_events = Event::whereDate("start", $date)->get();
    $events           = collect();
    foreach ($available_events as $available_event) {
      $seats_taken     = App\Ticket::where("event_id", $available_event->id)->count();
      $seats_available = $available_event->seats - $seats_taken;
      $start           = $available_event->start;
      $end             = $available_event->end;

      // This is an array!
      $event = [
        "title"   => "Not Available",
        "start"   => $start->toDateTimeString(),
        "end"     => $end->toDateTimeString(),
        "type_id" => (int) $available_event->type_id,
      ];

      $events->push($event);
      $event = [];
    }
    return response(["data" => $events]);
    //return [ "data" => $events];
  });
  // This route creates the reservations
  Route::post("createReservation", function (Request $request) {
    // Check for organization, add it if it doesn't exist
    if ((int) $request->schoolId != 0)
      $organization = Organization::find((int) $request->schoolId);
    else {
      // I do not trust users. Look for custom entered schools anyway.
      $organization = Organization::where("name", $request->school)->first();

      // If organization really doesnt exist then add it
      if (!$organization) {
        $organization             = new Organization;

        $organization->name       = $request->school;
        $organization->address    = $request->address;
        $organization->city       = $request->city;
        $organization->state      = $request->state;
        $organization->country    = "United States";
        $organization->zip        = $request->zip;
        $organization->phone      = $request->phone;
        $organization->fax        = null;
        $organization->email      = str_replace(" ", "", "{$request->school}@astral");
        $organization->website    = null;
        $organization->type_id    = 2;
        $organization->creator_id = 1;

        $organization->save();

        $organization = Organization::where("name", $request->school)->first();
      }

      // Create Organization User Account?
    }

    // Check if user exists, add if he/she doesn't
    $user = User::where("email", $request->email)->first();
    if (!$user) {
      $user                  = new User;

      $user->firstname       = $request->firstname;
      $user->lastname        = $request->lastname;
      $user->email           = $request->email;
      $user->type            = "individual";
      $user->role_id         = \App\Role::where("name", "Teacher")->first()->id;
      $user->organization_id = $organization->id;
      $user->membership_id   = 1;
      $user->address         = ((int) $request->schoolId == 0)
        ? $request->address
        : $organization->address;
      $user->city            = ((int) $request->schoolId == 0)
        ? $request->city
        : $organization->city;
      $user->state           = ((int) $request->schoolId == 0)
        ? $request->state
        : $organization->state;
      $user->zip             = ((int) $request->schoolId == 0)
        ? $request->zip
        : $organization->zip;
      $user->country         = "United States";
      $user->phone           = ((int) $request->schoolId == 0)
        ? ($request->cell ?? $request->phone)
        : $organization->phone;
      $user->active          = true;
      $user->staff           = false;
      $user->creator_id      = 1;
      $user->password        = bcrypt(str_random(10));

      $user->save();

      $user = User::where("email", $request->email)->first();
    }

    // Add first event to $events array
    $events_array = [];

    // Create event
    if (isset($request->firstShow)) {
      $firstEvent             = new Event;

      $firstEvent->start      = Carbon::parse($request->firstShowTime);
      $firstEvent->end        = $firstEvent->start->addHour();
      $firstEvent->memo       = null;
      $firstEvent->seats      = 180;
      $firstEvent->creator_id = 1;
      $firstEvent->type_id    = EventType::where("name", "School Groups")->first()->id;
      $firstEvent->public     = false;
      $firstEvent->show_id    = Show::find((int) $request->firstShow)->id;

      $firstEvent->save();

      array_push($events_array, $firstEvent->id);

      $firstEvent->memo()->create([
        "author_id" => 1,
        "message"   => "Created orgininally for {$user->fullname}, {$organization->name} (website).",
      ]);
    }

    if (isset($request->secondShow)) {
      $secondEvent = new Event; // avoid undefined error in json response

      if ($request->secondShowTime) {

        $secondEvent->start      = Carbon::parse($request->secondShowTime);
        $secondEvent->end        = $secondEvent->start->addHour();
        $secondEvent->memo       = null;
        $secondEvent->seats      = 180;
        $secondEvent->creator_id = 1;
        $secondEvent->type_id    = EventType::where("name", "School Groups")->first()->id;
        $secondEvent->public     = false;
        $secondEvent->show_id    = Show::find((int) $request->secondShow)->id; // change this to id

        $secondEvent->save();

        // Add first event to $events array
        array_push($events_array, $secondEvent->id);

        $secondEvent->memo()->create([
          "author_id" => 1,
          "message"   => "Created orgininally for {$user->fullname}, {$organization->name} (website).",
        ]);
      }
    }

    if (isset($request->events)) {
      foreach ($request->events as $event) {
        $event = Event::create([
          'start' => Carbon::parse($event['date']),
          'end'   => Carbon::parse($event['date'])->addHour(),
          'memo'  => null,
          'seats' => 180,
          'creator_id' => 1,
          'type_id' => EventType::where("name", "School Groups")->first()->id,
          'public' => false,
          'show_id' => Show::find((int) $event['show_id'])->id,
        ]);

        array_push($events_array, $event->id);

        $event->memo()->create([
          'author_id' => 1,
          'message'   => "Created orgininally for {$user->fullname}, {$organization->name} (website).",
        ]);
      }
    }


    // Calculate price

    // if one show
    $teacher_ticket = TicketType::where("name", "Teacher")->first();
    if (isset($request->firstShowTime) && !$request->secondShowTime && !isset($request->events)) {
      $student_ticket = TicketType::where("name", "Student")->first();
      //$teacher_ticket = TicketType::where("name", "Teacher")->first();
      $parent_ticket  = TicketType::where("name", "Parent")->first();

      $student_subtotal = (float) $request->students * (float) $student_ticket->price;

      $teacher_subtotal = (float) $request->teacher  * (float) $teacher_ticket->price;

      $parent_subtotal  = (float) $request->parents  * (float) $parent_ticket->price;
    }
    // if multishow
    elseif (!isset($request->firstShowTime) && $request->secondShowTime && !isset($request->events)) {
      $student_ticket = TicketType::where("name", "Multishow Student")->first();
      //$teacher_ticket = TicketType::where("name", "Teacher")->first();
      $parent_ticket  = TicketType::where("name", "Multishow Parent")->first();

      $student_subtotal = (float) $request->students * (float) $student_ticket->price * 2;

      $teacher_subtotal = (float) $request->teachers * (float) $teacher_ticket->price * 2;

      $parent_subtotal  = (float) $request->parents  * (float) $parent_ticket->price * 2;
    } else {
      if (count($request->events) == 1) {
        $student_ticket = TicketType::where("name", "Student")->first();
        //$teacher_ticket = TicketType::where("name", "Teacher")->first();
        $parent_ticket  = TicketType::where("name", "Parent")->first();

        $student_subtotal = (float) $request->students * (float) $student_ticket->price;

        $teacher_subtotal = (float) $request->teacher  * (float) $teacher_ticket->price;

        $parent_subtotal  = (float) $request->parents  * (float) $parent_ticket->price;
      } else {
        $student_ticket = TicketType::where("name", "Multishow Student")->first();
        //$teacher_ticket = TicketType::where("name", "Teacher")->first();
        $parent_ticket  = TicketType::where("name", "Multishow Parent")->first();

        $student_subtotal = (float) $request->students * (float) $student_ticket->price * count($request->events);

        $teacher_subtotal = (float) $request->teacher  * (float) $teacher_ticket->price * count($request->events);

        $parent_subtotal  = (float) $request->parents  * (float) $parent_ticket->price * count($request->events);
      }
    }

    // Need to figure out how to get custom ticket names for this

    // Create sale
    $sale                       = new Sale;

    $sale->creator_id           = 1;
    $sale->status               = "tentative";
    $sale->source               = "website";
    $sale->taxable              = $request->taxable == "true"; // add field for this on frontend
    $sale->subtotal             = (float) ($student_subtotal + $teacher_subtotal + $parent_subtotal);
    $sale->tax                  = $sale->taxable == "true" ? ((float) $sale->subtotal * ((float) \App\Setting::find(1)->tax / 100)) : 0;
    $sale->total                = (float) $sale->subtotal + (float) $sale->tax;
    $sale->refund               = false;
    $sale->customer_id          = $user->id;
    $sale->organization_id      = $organization->id;
    $sale->sell_to_organization = false;

    $sale->save();

    $sale->memo()->create([
      "author_id" => 1,
      "message" => "Created orgininally for {$user->fullname}, {$organization->name} (website).",
    ]);

    // Atach events to sale

    $sale->events()->attach($events_array);

    // Attach uniview or startalk to sale
    $product = \App\Product::where("name", $request->postShow)->first();

    $sale->products()->attach($product);

    // Add user created memo to sale

    if ($request->memo != null) {
      $sale->memo()->create([
        "author_id" => $user->id,
        "message"   => $request->memo,
      ]);
    }

    // Create tickets and attach it to events

    $tickets = [];

    // ** First Event ** //

    // Student Tickets , First Event

    if (isset($firstEvent)) {
      for ($s = 0; $s < (int) $request->students; $s++) {
        $tickets = array_prepend($tickets, [
          'ticket_type_id'  => $student_ticket->id,
          'event_id'        => $firstEvent->id,
          'customer_id'     => $user->id,
          'cashier_id'      => 1,
          'organization_id' => $organization->id,
        ]);
      }

      // Teacher Tickets, First Event

      for ($t = 0; $t < (int) $request->teachers; $t++) {
        $tickets = array_prepend($tickets, [
          'ticket_type_id'  => $teacher_ticket->id,
          'event_id'        => $firstEvent->id,
          'customer_id'     => $user->id,
          'cashier_id'      => 1,
          'organization_id' => $organization->id,
        ]);
      }

      // Parent Tickets, First Event
      if ((int) $request->parents > 0) {
        for ($p = 0; $p < (int) $request->parents; $p++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $parent_ticket->id,
            'event_id'        => $firstEvent->id,
            'customer_id'     => $user->id,
            'cashier_id'      => 1,
            'organization_id' => $organization->id,
          ]);
        }
      }
    }
    // ** Second Event ** //

    if ($request->secondShowTime != null) {
      // Student Tickets , Second Event
      for ($s = 0; $s < (int) $request->students; $s++) {
        $tickets = array_prepend($tickets, [
          'ticket_type_id'  => $parent_ticket->id,
          'event_id'        => $secondEvent->id,
          'customer_id'     => $user->id,
          'cashier_id'      => 1,
          'organization_id' => $organization->id,
        ]);
      }

      // Teacher Tickets, Second Event
      for ($t = 0; $t < (int) $request->teachers; $t++) {
        $tickets = array_prepend($tickets, [
          'ticket_type_id'  => $teacher_ticket->id,
          'event_id'        => $secondEvent->id,
          'customer_id'     => $user->id,
          'cashier_id'      => 1,
          'organization_id' => $organization->id,
        ]);
      }

      // Parent Tickets, Second Event
      if ((int) $request->parents > 0) {
        for ($p = 0; $p < (int) $request->parents; $p++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $parent_ticket->id,
            'event_id'        => $secondEvent->id,
            'customer_id'     => $user->id,
            'cashier_id'      => 1,
            'organization_id' => $organization->id,
          ]);
        }
      }
    }

    if (isset($request->events)) {
      foreach ($request->events as $key => $value) {
        // Student tickets
        for ($s = 0; $s < (int) $request->students; $s++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $student_ticket->id,
            'event_id'        => $events_array[$key],
            'customer_id'     => $user->id,
            'cashier_id'      => 1,
            'organization_id' => $organization->id,
          ]);
        }
        // Teacher tickets
        for ($t = 0; $t < (int) $request->teachers; $t++) {
          $tickets = array_prepend($tickets, [
            'ticket_type_id'  => $teacher_ticket->id,
            'event_id'        => $events_array[$key],
            'customer_id'     => $user->id,
            'cashier_id'      => 1,
            'organization_id' => $organization->id,
          ]);
        }

        // Parent tickets
        if ((int) $request->parents > 0) {
          for ($p = 0; $p < (int) $request->parents; $p++) {
            $tickets = array_prepend($tickets, [
              'ticket_type_id'  => $parent_ticket->id,
              'event_id'        => $events_array[$key],
              'customer_id'     => $user->id,
              'cashier_id'      => 1,
              'organization_id' => $organization->id,
            ]);
          }
        }
      }
    }

    $sale->tickets()->createMany($tickets);

    // Products? (star talk, uniview)

    return response(["message" => [
      "type"         => "success",
      "content"      => "Reservation created successfully!",
    ]]);
  });

  // This route will return shows in the database
  Route::get("shows", function (Request $request) {
    $shows = Show::where("active", true)->get();
    $shows = $shows->filter(function ($show) {
      return !$show->expired;
    });
    $shows = Show::whereIn('id', $shows->pluck('id'));

    if ($request->type) {
      $show_type = \App\ShowType::where("name", $request->type)->first();
      $shows = $shows->where("type_id", $show_type->id);
    }

    $shows = $request->has('paginate')
      ? $shows->paginate((int) $request->paginate)
      : $shows->paginate(10);

    $shows_array = [];

    /*foreach ($shows as $show) {
      array_push($shows_array, [
        "id"          => $show->id,
        "name"        => $show->name,
        "type"        => $show->category->name,
        "description" => $show->description,
        "cover"       => $show->cover,
        "duration"    => (int) $show->duration,
      ]);
    }*/

    return response($shows);
  });
  // This route will return shows in the database
  Route::get("organizations", function (Request $request) {
    $organizations = Organization::where("id", "!=", 1)->orderBy('name', 'asc')->get();
    $organization_array = [];
    foreach ($organizations as $organization) {
      array_push($organization_array, [
        "id"   => $organization->id,
        "name" => $organization->name,
        "type" => $organization->type->name,
      ]);
    }
    return response([
      "data" => $organization_array
    ]);
  });
  // This route will return all post shows
  Route::get("products", function () {
    $products = Product::where([
      ['type_id', 1],
      ['active', true],
      ['public', true],
    ])->get();
    return response([
      "data" => $products,
    ], 201);
  });

  // This route signs up users for newsletters and create and user account for them if one doesn't exist
  Route::post("newsletter", function(Request $request) {

    $validator = Validator::make($request->all(), [
      'firstname' => ['required', 'string', 'min:2', 'max:32'],
      'lastname'  => ['required', 'string', 'min:2', 'max:32'],
      'email'     => ['required', 'email', 'min:2', 'max:32'],
    ]);

    if ($validator->fails())
      return response()->json([
        'type' => 'error',
        'message' => 'Please fix the errors below.',
        'errors' => $validator->errors()
      ], 422);
    else
    {
      $user = User::where('email', $request->email)->first();
      $visitor_role = App\Role::where('name', 'Visitor')->first();
      $setting = App\Setting::find(1);

      if (!$user)
      {
        $user = new User();
        $user->firstname = ucwords($request->firstname);
        $user->lastname = ucwords($request->lastname);
        $user->email = strtolower($request->email);
        $user->password = Hash::make(str_random(10));
        $user->type = 'individual';
        $user->role_id = $visitor_role->id;
        $user->organization_id = 1;
        $user->membership_id = 1;
        $user->address = "Address";
        $user->city = "City";
        $user->state = "State";
        $user->country = "United States";
        $user->phone = $setting->phone;
        $user->active = true;
        $user->staff = false;
        $user->creator_id = 1;
        $user->save();
      }

      $user->newsletter = true;



      // Send email
      try {

        Mail::to($user->email)->send(new \App\Mail\NewsletterWelcome($user));

        $user->save();

        return response()->json([
          "message" => "Newsletter signup succesfull, $user->firstname!",
          "email" => $user->email,
        ], 201);

      } catch (\Exception $e) {
        return response()->json([
          "message" => "Please enter a valid email and try again"
        ], $e->getCode());
      }
    }
  });
});

Route::get("states", function () {
  $states = array_keys(App\Helpers\States::get());
  return response()->json($states, 201);
});

Route::group(['prefix' => 'cashier'], function () {
  Route::get('events', 'Api\Cashier\EventController@index');
  Route::get('users', 'Api\Cashier\UserController@index');
  Route::get('payment-methods', 'Api\Cashier\PaymentMethodController@index');
  Route::get('products', 'Api\Cashier\ProductController@index');
  Route::post('sales', 'Api\Cashier\SaleController@store');
});
