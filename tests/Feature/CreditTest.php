<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Credit;
use App\Models\ClientContact;
use App\DataMapper\InvoiceItem;
use Tests\MockAccountData;
use App\Utils\Traits\MakesHash;
use App\Repositories\InvoiceRepository;
use App\Repositories\CreditRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CreditTest extends TestCase
{
    use MakesHash;
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        Session::start();
        Model::reguard();

        $this->makeTestData();
    }

    public function testCreditEInvoiceValidation()
    {

        $credit_update = [
            'e_invoice' => [
                    'CreditNote' => [
                        'BillingReference' => [
                            [
                            'InvoiceDocumentReference' => [
                                'ID' => '',
                                'IssueDate' => '',
                            ],
                            ]
                        ],
                    ],
                ],
            
        ];

        $data = array_merge($this->credit->toArray(), $credit_update);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->putJson('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(422);
    }

    public function testCreditEInvoiceValidationWithProperNumber()
    {

        $credit_update = [
            'e_invoice' => [
                    'CreditNote' => [
                        'BillingReference' => [
                            [
                            'InvoiceDocumentReference' => [
                        'ID' => 'INV-123456S',
                        'IssueDate' => '',
                            ],
                    ],
                ],
            ],
            ],
        ];

        $data = array_merge($this->credit->toArray(), $credit_update);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->putJson('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(200);
    }

    public function testCreditEInvoiceValidationWithProperDate()
    {

        $credit_update = [
            'e_invoice' => [
                    'CreditNote' => [
                        'BillingReference' => [
                            [
                            'InvoiceDocumentReference' => [
                        'ID' => 'INV-123456S',
                        'IssueDate' => '2026-01-18',
                        ],
                    ],
                ],
            ],
            ],
        ];

        $data = array_merge($this->credit->toArray(), $credit_update);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->putJson('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(200);
    }


    public function testCreditEInvoiceValidationWithIncorrectDate()
    {

        $credit_update = [
            'e_invoice' => [
                    'CreditNote' => [
                        'BillingReference' => [
                            [
                                'InvoiceDocumentReference' => [
                                    'ID' => 'INV-123456S',
                                    'IssueDate' => '203326-01-118',
                                ],
                            ],
                        ],
                    ],
                ],
            ];

        $data = array_merge($this->credit->toArray(), $credit_update);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->putJson('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(422);
    }

    public function testCreditEInvoiceValidationWithIncorrectDateButPassesValidation()
    {

        $credit_update = [
            'e_invoice' => [
                    'CreditNote' => [
                        'BillingReference' => [
                            [
                    'InvoiceDocumentReference' => [
                        'ID' => 'INV-123456S',
                        'IssueDate' => '3000-01-11',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $data = array_merge($this->credit->toArray(), $credit_update);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->putJson('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(200);
    }


    #[TestWith([[]], 'omitted')]
    #[TestWith([['invoice_id' => null]], 'null')]
    #[TestWith([['invoice_id' => '', 'e_invoice' => null]], 'cloned credit')]
    public function testCreateCreditWithoutAnInvoiceLink(array $fields): void
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits', $fields + [
            'client_id' => $this->client->hashed_id,
            'line_items' => [['quantity' => 1, 'cost' => 100]],
        ])->assertOk();

        $credit = Credit::findOrFail($this->decodePrimaryKey($response->json('data.id')));
        $this->assertNull($credit->invoice_id);
        $this->assertEquals(100, $credit->amount);
    }

    public function testPeppolCreditNoteKeepsBillingReferenceWithoutLinkingTheInvoice(): void
    {
        $invoice = $this->invoice->service()->markPaid()->save()->fresh();
        $reference = ['ID' => $invoice->number, 'IssueDate' => $invoice->date];
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
            'X-REACT' => 'true',
        ])->postJson('/api/v1/credits', [
            'client_id' => $invoice->client->hashed_id,
            'invoice_id' => '',
            'line_items' => $invoice->line_items,
            'e_invoice' => ['CreditNote' => ['BillingReference' => [
                ['InvoiceDocumentReference' => $reference],
            ]]],
        ])->assertOk();

        $credit = Credit::findOrFail($this->decodePrimaryKey($response->json('data.id')));
        $this->assertNull($credit->invoice_id);
        $this->assertSame($reference, (array) data_get($credit->e_invoice, 'CreditNote.BillingReference.0.InvoiceDocumentReference'));
        $this->assertEquals($invoice->getAttributes(), $invoice->fresh()->getAttributes());
    }

    public function testPartialAmountWithPartialCreditAndPaymentDeletedBalance()
    {

        $c = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'balance' => 0,
            'paid_to_date' => 0,
        ]);

        $ii = new InvoiceItem();
        $ii->cost = 100;
        $ii->quantity = 1;
        $ii->product_key = 'xx';
        $ii->notes = 'yy';

        $i = \App\Models\Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $c->id,
            'tax_name1' => '',
            'tax_name2' => '',
            'tax_name3' => '',
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'discount' => 0,
            'line_items' => [
                $ii
            ],
            'status_id' => 1,
        ]);

        $repo = new InvoiceRepository();
        $repo->save([], $i);

        $i = $i->calc()->getInvoice();
        $i = $i->service()->markSent()->save();

        $this->assertEquals(100, $i->balance);
        $this->assertEquals(100, $i->amount);

        $cr = \App\Models\Credit::factory()->create([
                'company_id' => $this->company->id,
                'user_id' => $this->user->id,
                'client_id' => $c->id,
                'tax_name1' => '',
                'tax_name2' => '',
                'tax_name3' => '',
                'tax_rate1' => 0,
                'tax_rate2' => 0,
                'tax_rate3' => 0,
                'discount' => 0,
                'line_items' => [
                    $ii
                ],
                'status_id' => 1,
            ]);

        $repo = new CreditRepository();
        $repo->save([], $cr);

        $cr = $cr->calc()->getInvoice();
        $cr = $cr->service()->markSent()->save();

        $this->assertEquals(100, $cr->balance);
        $this->assertEquals(100, $cr->amount);


        $data = [
                'date' => '2020/12/12',
                'client_id' => $c->hashed_id,
                'amount' => 10,
                'invoices' => [
                    [
                        'invoice_id' => $i->hashed_id,
                        'amount' => 10
                    ],
                ],
                'credits' => [
                    [
                        'credit_id' => $cr->hashed_id,
                        'amount' => 10
                    ]
                ],
            ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/payments', $data);

        $response->assertStatus(200);

        $arr = $response->json();

        $this->assertEquals(10, $arr['data']['amount']);

        $this->assertEquals(20, $c->fresh()->paid_to_date);
        $this->assertEquals(90, $i->fresh()->balance);
        $this->assertEquals(90, $cr->fresh()->balance);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->deleteJson('/api/v1/payments/'.$arr['data']['id']);

        $response->assertStatus(200);

        $this->assertEquals(100, $i->fresh()->balance);
        $this->assertEquals(100, $cr->fresh()->balance);
        $this->assertEquals(100, $c->fresh()->balance);
        $this->assertEquals(0, $c->fresh()->paid_to_date);


    }

    public function testCreditPaymentsPaidToDates()
    {
        $c = Client::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'balance' => 0,
        ]);

        $ii = new InvoiceItem();
        $ii->cost = 100;
        $ii->quantity = 1;
        $ii->product_key = 'xx';
        $ii->notes = 'yy';

        $i = \App\Models\Invoice::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $c->id,
            'tax_name1' => '',
            'tax_name2' => '',
            'tax_name3' => '',
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'discount' => 0,
            'line_items' => [
                $ii
            ],
            'status_id' => 1,
        ]);

        $i->save();

        $i->calc()->getInvoice();

        $i->service()->markSent()->save();

        $cr = Credit::factory()->create([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $c->id,
            'tax_name1' => '',
            'tax_name2' => '',
            'tax_name3' => '',
            'tax_rate1' => 0,
            'tax_rate2' => 0,
            'tax_rate3' => 0,
            'discount' => 0,
            'line_items' => [
                $ii
            ],
            'status_id' => 1,
        ]);


        $cr->calc()->getCredit();
        $cr->service()->markSent()->save();

        $c->refresh();

        $this->assertEquals(100, $i->balance);
        $this->assertEquals(100, $i->amount);
        $this->assertEquals(0, $i->paid_to_date);
        $this->assertEquals(2, $i->status_id);

        $this->assertEquals(100, $cr->balance);
        $this->assertEquals(100, $cr->amount);
        $this->assertEquals(0, $cr->paid_to_date);
        $this->assertEquals(2, $cr->status_id);

        $this->assertEquals(100, $c->balance);
        $this->assertEquals(0, $c->paid_to_date);

        $data = [
            'date' => '2020/12/12',
            'client_id' => $c->hashed_id,
            'invoices' => [
                [
                    'invoice_id' => $i->hashed_id,
                    'amount' => 100
                ],
            ],
            'credits' => [
                [
                    'credit_id' => $cr->hashed_id,
                    'amount' => 100
                ]
            ],
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/payments', $data);

        $response->assertStatus(200);
        $arr = $response->json();

        $p_id = $arr['data']['id'];
        $i = $i->fresh();
        $cr = $cr->fresh();
        $c = $c->fresh();

        $this->assertEquals(0, $i->balance);
        $this->assertEquals(100, $i->paid_to_date);
        $this->assertEquals(4, $i->status_id);

        $this->assertEquals(0, $cr->balance);
        $this->assertEquals(100, $cr->paid_to_date);
        $this->assertEquals(4, $i->status_id);


        $this->assertEquals(100, $c->paid_to_date);
        $this->assertEquals(0, $c->balance);

        $p = \App\Models\Payment::find($this->decodePrimaryKey($p_id));

        $this->assertEquals(0, $p->amount);
        $this->assertEquals(0, $p->applied);

        $response = $this->withHeaders([
                    'X-API-SECRET' => config('ninja.api_secret'),
                    'X-API-TOKEN' => $this->token,
                ])->deleteJson("/api/v1/payments/{$p_id}");

        $response->assertStatus(200);

        $i = $i->fresh();
        $cr = $cr->fresh();
        $c = $c->fresh();

        $this->assertEquals(100, $i->balance);
        $this->assertEquals(100, $i->amount);
        $this->assertEquals(0, $i->paid_to_date);
        $this->assertEquals(2, $i->status_id);

        $this->assertEquals(100, $cr->balance);
        $this->assertEquals(100, $cr->amount);
        $this->assertEquals(2, $cr->status_id);
        $this->assertEquals(0, $cr->paid_to_date);

        $this->assertEquals(100, $c->balance);
        $this->assertEquals(0, $c->paid_to_date);


        $response = $this->withHeaders([
                    'X-API-SECRET' => config('ninja.api_secret'),
                    'X-API-TOKEN' => $this->token,
                ])->deleteJson("/api/v1/credits/{$cr->hashed_id}");

        $response->assertStatus(200);

        $cr = $cr->fresh();

        $this->assertEquals(true, $cr->is_deleted);

        $this->assertEquals(100, $c->balance);
        $this->assertEquals(0, $c->paid_to_date);


    }

    public function testApplicableFilters()
    {
        Credit::where('company_id', $this->company->id)->cursor()->each(function ($c) { $c->forceDelete(); });

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits');

        $response->assertStatus(200);
        $arr = $response->json();
        $this->assertCount(0, $arr['data']);

        $c = Credit::factory()->create([
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'client_id' => $this->client->id,
            'status_id' => Credit::STATUS_DRAFT,
            'due_date' => null,
            'date' => now(),
        ]);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits');

        $response->assertStatus(200);
        $arr = $response->json();

        $this->assertCount(1, $arr['data']);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?applicable=true');

        $response->assertStatus(200);
        $arr = $response->json();

        $this->assertCount(0, $arr['data']);

        $c->status_id = Credit::STATUS_SENT;
        $c->amount = 20;
        $c->balance = 20;
        $c->save();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?applicable=true');

        $response->assertStatus(200);
        $arr = $response->json();
        $this->assertCount(1, $arr['data']);

        $c->status_id = Credit::STATUS_SENT;
        $c->amount = 20;
        $c->balance = 20;
        $c->due_date = now()->subYear();
        $c->save();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?applicable=true');

        $response->assertStatus(200);
        $arr = $response->json();
        $this->assertCount(0, $arr['data']);

        $c->status_id = Credit::STATUS_SENT;
        $c->amount = 20;
        $c->balance = 20;
        $c->due_date = now()->addYear();
        $c->save();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?applicable=true');

        $response->assertStatus(200);
        $arr = $response->json();
        $this->assertCount(1, $arr['data']);

        $c->status_id = Credit::STATUS_APPLIED;
        $c->amount = 20;
        $c->balance = 20;
        $c->due_date = now()->addYear();
        $c->save();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?applicable=true');

        $response->assertStatus(200);
        $arr = $response->json();
        $this->assertCount(0, $arr['data']);



    }

    public function testQuoteDownloadPDF()
    {
        $i = $this->credit->invitations->first();

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get("/api/v1/credit/{$i->key}/download");

        $response->assertStatus(200);
        $this->assertTrue($response->headers->get('content-type') == 'application/pdf');
    }


    public function testBulkActions()
    {
        $data = [
            'action' => 'archive',
            'ids' => [$this->credit->hashed_id]
        ];

        $response = $this->withHeaders([
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits/bulk', $data)
          ->assertStatus(200);


        $data = [
            'ids' => [$this->credit->hashed_id],
            'action' => 'restore'
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits/bulk', $data)
          ->assertStatus(200);

        $data = [
            'ids' => [$this->credit->hashed_id],
            'action' => 'delete'
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits/bulk', $data)
          ->assertStatus(200);
    }


    public function testCreditGetClientStatus()
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits?client_status=draft'.$this->encodePrimaryKey($this->bank_transaction->id));

        $response->assertStatus(200);
    }

    public function testCreditsList()
    {
        Client::factory()->count(3)->create(['user_id' => $this->user->id, 'company_id' => $this->company->id])->each(function ($c) {
            ClientContact::factory()->create([
                'user_id' => $this->user->id,
                'client_id' => $c->id,
                'company_id' => $this->company->id,
                'is_primary' => 1,
            ]);

            ClientContact::factory()->create([
                'user_id' => $this->user->id,
                'client_id' => $c->id,
                'company_id' => $this->company->id,
            ]);
        });

        $client = Client::all()->first();

        Credit::factory()->create(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'client_id' => $this->client->id]);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits');

        $response->assertStatus(200);
    }

    public function testCreditRESTEndPoints()
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id));

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->get('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id).'/edit');

        $response->assertStatus(200);

        $credit_update = [
            'tax_name1' => 'dippy',
        ];

        $this->assertNotNull($this->credit);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $credit_update)
            ->assertStatus(200);
    }

    public function testPostNewCredit()
    {
        $credit = [
            'status_id' => 1,
            'number' => 'dfdfd',
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => '34343xx43',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'client_id' => $this->encodePrimaryKey($this->client->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits/', $credit)
            ->assertStatus(200);
    }

    public function testDeleteCredit()
    {
        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->delete('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id));

        $response->assertStatus(200);
    }

    public function testDuplicateNumberCatch()
    {
        $data = [
            'status_id' => 1,
            'number' => 'dfdfd',
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => '3434343',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'client_id' => $this->encodePrimaryKey($this->client->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits', $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits', $data);

        $response->assertStatus(422);
    }

    public function testCreditPut()
    {
        $data = [
            'status_id' => 1,
            'number' => 'dfdfd',
            'discount' => 0,
            'is_amount_discount' => 1,
            'number' => '3434343',
            'public_notes' => 'notes',
            'is_deleted' => 0,
            'custom_value1' => 0,
            'custom_value2' => 0,
            'custom_value3' => 0,
            'custom_value4' => 0,
            'status' => 1,
            'client_id' => $this->encodePrimaryKey($this->client->id),
        ];

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->put('/api/v1/credits/'.$this->encodePrimaryKey($this->credit->id), $data);

        $response->assertStatus(200);

        $response = $this->withHeaders([
            'X-API-SECRET' => config('ninja.api_secret'),
            'X-API-TOKEN' => $this->token,
        ])->postJson('/api/v1/credits/', $data);

        $response->assertStatus(422);
    }
}
