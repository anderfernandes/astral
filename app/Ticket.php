<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{

    protected $fillable = [
      'ticket_type_id', 'event_id', 'customer_id', 'cashier_id', 'organization_id'
    ];

    protected $casts = [
      'id' => 'int',
      'event_id' => 'int',
      'sale_id' => 'int',
      'customer_id' => 'int',
      'cashier_id' => 'int',
      'ticket_type_id' => 'int',
      'organization_id' => 'int'
    ];

    protected $with = ['type'];

    public function sale()
    {
      return $this->belongsTo('App\Sale');
    }

    public function event()
    {
      return $this->belongsTo('App\Event', 'event_id');
    }

    public function type()
    {
      return $this->belongsTo('App\TicketType', 'ticket_type_id');
    }
}
