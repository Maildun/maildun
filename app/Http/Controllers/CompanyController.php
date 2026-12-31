<?php

namespace App\Http\Controllers;

use App\Actions\Companies\DeleteCompany;
use App\Actions\Companies\SaveCompany;
use App\Concerns\ReadsQueryFilters;
use App\Concerns\SearchesText;
use App\Http\Requests\SaveCompanyRequest;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class CompanyController extends Controller
{
    use ReadsQueryFilters;
    use SearchesText;

    public function index(Request $request, Team $currentTeam): Response
    {
        Gate::authorize('viewAny', [Company::class, $currentTeam]);
        $filters = $this->indexFilters($request);

        $companies = $currentTeam->companies()
            ->with('domains:id,company_id,domain')
            ->withCount('contacts')
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $query->where(fn ($companyQuery) => $this->whereAnyColumnContains($companyQuery, ['name'], $filters['search'])
                    ->orWhereHas('domains', fn ($domainQuery) => $this->whereAnyColumnContains($domainQuery, ['domain'], $filters['search'])));
            });

        $companies = match ($filters['sort']) {
            'oldest' => $companies->oldest('created_at')->orderBy('id'),
            'name' => $companies->orderBy('normalized_name')->orderBy('id'),
            'contacts' => $companies->orderByDesc('contacts_count')->latest()->orderByDesc('id'),
            default => $companies->latest()->orderByDesc('id'),
        };

        return Inertia::render('companies/index', [
            'companies' => $companies->paginate(20)->withQueryString()->through(fn (Company $company): array => $this->payload($company)),
            'filters' => $filters,
            'canManage' => Gate::allows('create', [Company::class, $currentTeam]),
        ]);
    }

    public function store(SaveCompanyRequest $request, Team $currentTeam, SaveCompany $saveCompany): RedirectResponse
    {
        Gate::authorize('create', [Company::class, $currentTeam]);
        $company = $saveCompany->handle($currentTeam, null, $request->validated('name'), $request->validated('domains'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Company created.')]);

        return to_route('companies.show', [$currentTeam, $company]);
    }

    public function show(Request $request, Team $currentTeam, Company $company): Response|RedirectResponse
    {
        Gate::authorize('view', $company);
        $filters = $this->showFilters($request);

        // The audience's key, so the filter reads the memberships alone
        // instead of joining audiences to compare uuids. An unknown audience
        // stays null and matches nobody.
        $audienceId = $filters['audience'] !== ''
            ? $currentTeam->audiences()->where('uuid', $filters['audience'])->value('id')
            : null;

        $contacts = $company->contacts()
            ->with([
                'tags:id,uuid,name,color',
                // The table names each audience, so only the membership keys load.
                'subscribers:id,contact_id,audience_id',
                'subscribers.audience:id,uuid,name',
            ])
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $this->wherePersonContains($query, $filters['search']);
            })
            ->when($filters['audience'] !== '', fn ($query) => $query->whereHas(
                'subscribers',
                fn ($membership) => $membership->where('audience_id', $audienceId),
            ))
            ->orderByName()
            ->paginate(20)
            ->withQueryString();

        // Contacts can move to another company, leaving the page past the end.
        if ($contacts->isEmpty() && $contacts->currentPage() > 1) {
            return redirect($contacts->url($contacts->lastPage()));
        }

        return Inertia::render('companies/show', [
            'company' => [
                ...$this->payload($company->load('domains')),
                'contacts' => $contacts
                    ->through(fn (Contact $contact): array => [
                        'uuid' => $contact->uuid,
                        'email' => $contact->email,
                        'first_name' => $contact->first_name,
                        'last_name' => $contact->last_name,
                        'company_assignment_mode' => $contact->company_assignment_mode->value,
                        'avatar' => $contact->avatar,
                        'company' => [
                            'uuid' => $company->uuid,
                            'name' => $company->name,
                        ],
                        'tags' => array_values($contact->tags->map(fn (Tag $tag): array => [
                            'uuid' => $tag->uuid,
                            'name' => $tag->name,
                            'color' => $tag->color,
                        ])->all()),
                        'audiences_count' => $contact->subscribers->count(),
                        'audiences' => $contact->subscribers
                            ->map(fn (Subscriber $subscriber): array => [
                                'uuid' => $subscriber->audience->uuid,
                                'name' => $subscriber->audience->name,
                            ])
                            ->values()
                            ->all(),
                        'created_at' => $contact->created_at?->toISOString(),
                    ]),
            ],
            // Only the contact dialog needs these; it loads them when it opens.
            'companies' => Inertia::optional(fn () => $currentTeam->companies()->alphabetical()->get(['uuid', 'name'])),
            // Closures, so a visit that asks only for the company's contacts,
            // such as a filter or page change, does not load the option lists.
            'audiences' => fn () => $currentTeam->audiences()->orderBy('name')->get(['uuid', 'name']),
            'tags' => fn () => $currentTeam->tags()->orderBy('name')->get(['uuid', 'name', 'color']),
            'filters' => $filters,
            'canManage' => Gate::allows('update', $company),
            'canManageContacts' => Gate::allows('create', [Contact::class, $currentTeam]),
        ]);
    }

    public function update(SaveCompanyRequest $request, Team $currentTeam, Company $company, SaveCompany $saveCompany): RedirectResponse
    {
        Gate::authorize('update', $company);
        $saveCompany->handle($currentTeam, $company, $request->validated('name'), $request->validated('domains'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Company updated.')]);

        return back();
    }

    public function destroy(Team $currentTeam, Company $company, DeleteCompany $deleteCompany): RedirectResponse
    {
        Gate::authorize('delete', $company);
        $deleteCompany->handle($currentTeam, $company);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Company deleted.')]);

        return to_route('companies.index', $currentTeam);
    }

    /** @return array{uuid: string, name: string, favicon: string, domains: list<string>, contacts_count: int, created_at: string|null} */
    private function payload(Company $company): array
    {
        return [
            'uuid' => $company->uuid,
            'name' => $company->name,
            'favicon' => $company->faviconOrFallbackUrl(),
            'domains' => array_values($company->domains->sortBy('id')->pluck('domain')->all()),
            'contacts_count' => $company->contacts_count ?? $company->contacts()->count(),
            'created_at' => $company->created_at?->toISOString(),
        ];
    }

    /** @return array{search: string, sort: string} */
    private function indexFilters(Request $request): array
    {
        $sort = $this->queryFilter($request, 'sort');

        return [
            'search' => $this->queryFilter($request, 'search'),
            'sort' => in_array($sort, ['oldest', 'name', 'contacts'], true) ? $sort : 'newest',
        ];
    }

    /** @return array{search: string, audience: string} */
    private function showFilters(Request $request): array
    {
        $audience = $this->queryFilter($request, 'audience');

        return [
            'search' => $this->queryFilter($request, 'search'),
            'audience' => Str::isUuid($audience) ? $audience : '',
        ];
    }
}
