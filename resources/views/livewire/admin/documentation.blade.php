@php
    $link = 'font-medium text-brand-text hover:underline';
    $h2 = 'text-title-3';
    $h3 = 'mt-6 text-[17px] font-semibold tracking-[-0.01em]';
    $p = 'mt-2 text-[15px] leading-relaxed text-ink-secondary';
    $list = 'mt-2 list-disc space-y-1.5 pl-5 text-[15px] leading-relaxed text-ink-secondary marker:text-ink-tertiary';
    $olist = 'mt-2 list-decimal space-y-1.5 pl-5 text-[15px] leading-relaxed text-ink-secondary marker:text-ink-tertiary';
    $zoneLabel = fn (int $zone): string => \App\Services\ZoneResolver::zoneLabel($zone);
@endphp

<div class="grid gap-6 lg:grid-cols-[220px_minmax(0,1fr)]">
    {{-- Sommaire, fixe à gauche sur grand écran. --}}
    <nav class="lg:sticky lg:top-20 lg:self-start" aria-label="Sommaire">
        <x-ui.card padding="p-4">
            <p class="text-footnote font-semibold text-ink-tertiary uppercase">Sommaire</p>
            <ol class="mt-2 space-y-1.5 text-[14px]">
                <li><a href="#prerequis" class="{{ $link }}">1. Prérequis d'un événement</a></li>
                <li><a href="#evenement" class="{{ $link }}">2. Créer un événement complet</a></li>
                <li><a href="#vente" class="{{ $link }}">3. Valider et ouvrir la vente</a></li>
                <li><a href="#apres-vente" class="{{ $link }}">4. Après l'ouverture</a></li>
                <li><a href="#compagnie" class="{{ $link }}">5. Rendre une compagnie opérationnelle</a></li>
                <li><a href="#compagnies" class="{{ $link }}">6. État des compagnies</a></li>
                <li><a href="#evenements" class="{{ $link }}">7. Événements en cours de préparation</a></li>
            </ol>
        </x-ui.card>
    </nav>

    <div class="min-w-0 space-y-6">
        {{-- 1. Prérequis --}}
        <x-ui.card id="prerequis" class="scroll-mt-20">
            <h2 class="{{ $h2 }}">1. Prérequis avant de créer un événement</h2>
            <p class="{{ $p }}">Ces éléments se choisissent dans des listes à l'étape 1 : ils doivent exister avant. Le compteur indique ce qui est déjà en place.</p>
            <div class="mt-4 overflow-x-auto rounded-[var(--radius-card)] ring-1 ring-hairline">
                <table class="ui-table ui-table--compact">
                    <thead><tr><th>Élément</th><th>Pourquoi</th><th class="text-right">En place</th><th></th></tr></thead>
                    <tbody>
                        <tr>
                            <td class="font-medium">Lieu de l'événement</td>
                            <td class="text-ink-secondary">Sa position GPS sert à calculer la distance, donc la zone tarifaire, de chaque point d'embarquement.</td>
                            <td class="text-right tabular-nums">{{ $prerequisites['venues'] }}</td>
                            <td class="text-right"><a href="{{ route('admin.venues') }}" class="{{ $link }}">Lieux</a></td>
                        </tr>
                        <tr>
                            <td class="font-medium">Catégorie</td>
                            <td class="text-ink-secondary">Obligatoire ; sert de filtre dans les applications.</td>
                            <td class="text-right tabular-nums">{{ $prerequisites['categories'] }}</td>
                            <td class="text-right"><a href="{{ route('admin.categories') }}" class="{{ $link }}">Catégories</a></td>
                        </tr>
                        <tr>
                            <td class="font-medium">Promoteur validé et son chef de projet transport</td>
                            <td class="text-ink-secondary">L'organisateur de l'événement. Son chef de projet transport (un compte de son équipe) est obligatoire pour proposer l'événement.</td>
                            <td class="text-right tabular-nums">{{ $prerequisites['promoters'] }}</td>
                            <td class="text-right"><a href="{{ route('admin.promoters') }}" class="{{ $link }}">Promoteurs</a></td>
                        </tr>
                        <tr>
                            <td class="font-medium">Compagnie de transport opérationnelle</td>
                            <td class="text-ink-secondary">Active, avec ses lignes par défaut, sa flotte et son personnel (voir <a href="#compagnie" class="{{ $link }}">section 5</a>).</td>
                            <td class="text-right tabular-nums">{{ $companies->filter(fn ($row) => collect($row['checks'])->every('ok'))->count() }} / {{ $companies->count() }}</td>
                            <td class="text-right"><a href="#compagnies" class="{{ $link }}">État</a></td>
                        </tr>
                        <tr>
                            <td class="font-medium">Offres actives</td>
                            <td class="text-ink-secondary">Standard, Premium, Gold : nom, description, ordre et activation.</td>
                            <td class="text-right tabular-nums">{{ $prerequisites['offers'] }}</td>
                            <td class="text-right"><a href="{{ route('admin.offers') }}" class="{{ $link }}">Offres</a></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="{{ $p }}">Un événement peut aussi partir d'une <a href="{{ route('admin.event-requests') }}" class="{{ $link }}">demande d'un promoteur</a> : « Accepter » ouvre la création préremplie avec sa demande.</p>
        </x-ui.card>

        {{-- 2. Étapes --}}
        <x-ui.card id="evenement" class="scroll-mt-20">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <h2 class="{{ $h2 }}">2. Créer un événement complet</h2>
                <x-ui.button size="sm" :href="route('admin.events.create')" icon="plus">Nouvel événement</x-ui.button>
            </div>
            <p class="{{ $p }}">L'éditeur compte 5 onglets ; le 5e (bus et places) est facultatif. Les onglets 2 à 5 s'ouvrent après le premier enregistrement de l'étape 1. Le panneau de droite affiche en permanence la liste de contrôle : chaque ligne rouge indique ce qui manque et mène à l'étape concernée. Tout reste modifiable à tout moment, même après l'ouverture de la vente.</p>

            <h3 class="{{ $h3 }}">Étape 1 · Informations</h3>
            <ul class="{{ $list }}">
                <li><strong>Nom</strong> (150 caractères max.), <strong>catégorie</strong> et <strong>description</strong> affichée aux spectateurs (facultative, 2 000 caractères max.).</li>
                <li><strong>Lieu</strong>, <strong>date</strong>, <strong>heure de début</strong> et <strong>fin prévue</strong> (obligatoirement après le début ; une fin avant le début passe au lendemain). Ouverture des portes facultative.</li>
                <li><strong>Pass estimés</strong> : facultatif, aide la compagnie à dimensionner ses bus.</li>
                <li><strong>Promoteur</strong> puis son <strong>chef de projet transport</strong> : sans chef de projet, l'événement ne peut pas être proposé.</li>
                <li><strong>Compagnie de transport</strong> : seules les compagnies actives sont proposées. S'il n'y en a qu'une, elle est choisie d'office ; s'il y en a plusieurs, choisissez celle qui assure le transport. Elle ne change plus une fois l'événement proposé.</li>
                <li><strong>Commission ACCES EVENT (%)</strong> reprise de la compagnie, et <strong>frais de paiement client (%)</strong> ({{ $feeRate }} % par défaut), ajoutés au prix payé par le spectateur.</li>
                <li>Changer la date décale automatiquement les horaires des points d'embarquement.</li>
            </ul>

            <h3 class="{{ $h3 }}">Étape 2 · Points d'embarquement</h3>
            <ul class="{{ $list }}">
                <li><strong>Reprendre les lignes de la compagnie</strong> : un clic crée un point par ligne habituelle desservant le lieu. Horaires proposés : départ aller = début − durée du trajet − 30 min (arrondi au quart d'heure), départ retour = fin prévue + 30 min.</li>
                <li><strong>Ajouter un point</strong> à la main : commune (13 communes d'Abidjan), lieu de montée, position sur la carte (recherche d'adresse ou clic), départ aller et départ retour, durée du trajet (facultative). Choisir un « lieu habituel » de la compagnie remplit la commune, le lieu et la position.</li>
                <li><strong>Points de ramassage</strong> (menu Points de ramassage) : catalogue de l'admin, plusieurs points par commune dont un principal, avec leurs arrêts, pour tous les lieux ou réservés à un lieu. Choisir une commune reprend son point principal (ou la liste « Point de ramassage » pour en choisir un autre) : nom, position, durée de trajet, horaires proposés comme ci-dessus, et ses arrêts recopiés à l'enregistrement. Tout reste modifiable ; changer le catalogue ne modifie pas les événements déjà créés.</li>
                <li><strong>Zone tarifaire</strong> calculée depuis la distance au lieu : zone 1 {{ $zoneLabel(1) }}, zone 2 {{ $zoneLabel(2) }}, zone 3 {{ $zoneLabel(3) }}. On peut la forcer avec une justification.</li>
                <li><strong>Règles</strong> : au moins un point ; le départ aller précède le début de l'événement ; le départ retour est après la fin prévue.</li>
                <li>Un point saisi à moins de 500 m d'une ligne de la compagnie (même commune) y est rattaché : ses bus comptent dans la capacité.</li>
                <li>Un point qui a déjà des commandes ne se supprime pas : passer par « Annuler ou reporter ».</li>
                <li><strong>Points d'arrêt</strong> (facultatifs, bouton « Arrêts » de chaque point) : arrêts du bus en route vers le lieu, avec leur position et le passage en minutes après le départ (au plus la durée du trajet). Même prix et même QR que le point ; les spectateurs les voient avant l'achat, choisissent leur arrêt et sont prévenus à l'approche du bus (GPS). Supprimer un arrêt renvoie ceux qui l'avaient choisi au point.</li>
            </ul>

            <h3 class="{{ $h3 }}">Étape 3 · Grille tarifaire</h3>
            <ul class="{{ $list }}">
                <li><strong>Offres proposées</strong> : cocher Standard, Premium et/ou Gold (seules les offres actives sont proposées). Une offre déjà vendue ne se décoche pas.</li>
                <li><strong>Prix</strong> en FCFA, hors frais, par type de Pass (aller-retour, aller simple, retour simple), par zone et par offre.</li>
                <li><strong>Aller-retour obligatoire</strong> pour chaque zone utilisée par un point et chaque offre cochée.</li>
                <li><strong>Aller simple et retour simple</strong> : prix libres, sans lien avec l'aller-retour. Case vide = ce type de Pass n'est pas vendu pour cette zone et cette offre.</li>
                <li>En cas d'erreur, un encadré rouge liste chaque montant à corriger avec la fourchette attendue.</li>

            </ul>

            <h3 class="{{ $h3 }}">Étape 4 · Canaux &amp; publication</h3>
            <ul class="{{ $list }}">
                <li><strong>Canaux de vente</strong> : Web, Application mobile, WhatsApp. Au moins un. L'événement n'apparaît dans l'application que si le canal « Application mobile » est coché.</li>
                <li><strong>Mettre en avant</strong> : l'événement remonte en tête des listes.</li>
                <li><strong>Visuel</strong> : image de 4 Mo maximum.</li>
                <li><strong>Zones de dépose et de reprise</strong> : au moins une zone « Dépose aller » et une zone « Reprise retour » (nom, position, rayon de 20 à 2 000 m, heure facultative). Une zone « Accueil ACCES TRANS » est facultative. Le promoteur peut aussi les ajuster dans son espace.</li>
            </ul>
        
            <h3 class="{{ $h3 }}">Étape 5 · Bus et places (facultatif)</h3>
            <ul class="{{ $list }}">
                <li><strong>Bus et places par offre</strong> (<strong>facultatif</strong>) : nombre de bus × places par bus = capacité de l'offre. On la fixe en général vers J-2, quand les ventes donnent une idée du besoin. Tant qu'elle est vide, l'offre se vend sans limite de places ; une fois fixée, la vente s'arrête quand elle est atteinte. Si la compagnie a des lignes vers le lieu, elle est reprise de ces lignes à l'ouverture de la vente. Elle ne descend jamais sous les places déjà vendues. Un avertissement orange signale une flotte insuffisante ou pas encore saisie.</li>
            </ul>
        </x-ui.card>

        {{-- 3. Validation et vente --}}
        <x-ui.card id="vente" class="scroll-mt-20">
            <h2 class="{{ $h2 }}">3. Valider l'événement et ouvrir la vente</h2>
            <ol class="{{ $olist }}">
                <li><strong>Proposer à la compagnie</strong> (panneau de droite) : possible quand les informations, les points et la grille sont complets.
                    <ul class="mt-1 list-disc pl-5">
                        <li>Si la compagnie a des lignes par défaut vers ce lieu (ou vers tous les lieux), le bouton s'appelle <strong>« Valider l'événement »</strong> : l'événement est <strong>accepté d'office</strong> et la capacité vide est reprise des lignes.</li>
                        <li>Sinon, la compagnie reçoit la proposition dans « Événements proposés » et l'ouvre sur sa page détaillée (informations, carte, offres, points, prix, conditions financières) : elle accepte, ou ouvre une négociation (tarifs, volume) à laquelle on répond dans le panneau.</li>
                    </ul>
                </li>
                <li><strong>Bus et places</strong> (facultatif à ce stade) : fixés à l'onglet 5 par l'admin, repris des lignes, ou saisis par la compagnie, en général vers J-2.</li>
                <li><strong>Ouvrir la vente</strong> : possible quand l'événement est accepté et que la liste de contrôle est verte (informations, points, grille, canaux et zones, acceptation). Les bus et places ne sont pas exigés.</li>
                <li><strong>Visible dans l'application</strong> quand il est en vente, que le canal « Application mobile » est coché et que sa fin n'est pas passée.</li>
            </ol>
        </x-ui.card>

        {{-- 4. Après l'ouverture --}}
        <x-ui.card id="apres-vente" class="scroll-mt-20">
            <h2 class="{{ $h2 }}">4. Après l'ouverture de la vente</h2>
            <ul class="{{ $list }}">
                <li><strong>Modifications</strong> : informations, points, grille, capacité et publication restent modifiables. Les Pass vendus gardent leur prix ; les spectateurs ne sont pas prévenus.</li>
                <li><strong>Annuler ou reporter…</strong> (bas du panneau de droite de l'événement) : annulation de l'événement ou d'un départ avec remboursement intégral, ou report à une nouvelle date ; les détenteurs de Pass sont prévenus par SMS et notification.</li>
                <li><strong>Supprimer définitivement</strong> (liste des événements, super administrateur seulement) : efface l'événement et tout ce qui lui est lié (commandes, Pass, paiements, remboursements, reversements, missions, scans, points, avis, réclamations). L'écran montre ce qui sera effacé et demande de retaper le nom ; un récapitulatif reste dans le journal d'audit. Les spectateurs ne sont ni prévenus ni remboursés : pour annuler un événement vendu, préférer « Annuler ou reporter ».</li>
                <li><strong>Vers J-2</strong> : fixer bus × places par offre (onglet 5) d'après les ventes ; à partir de là, la vente s'arrête quand la capacité est atteinte.</li>
                <li><strong>Côté compagnie</strong> : <em>Flotte et équipages</em> → convoyeur et chauffeur habituels de chaque bus (une fois pour toutes) ; <em>Départs</em> → chaque départ se crée à la main : événement, convoyeur, chauffeur (facultatif), bus et point de montée, heure, case « Avec retour ». L'offre du départ est la gamme du bus. Le convoyeur voit aussitôt ses missions dans l'app pro. Les Pass ne sont pas réservés dans un bus : tout bus du point de montée et de l'offre les accepte. Bus de réserve et équipes techniques : section facultative de la même page ; le jour J, <em>Exploitation en direct</em>.</li>
                <li><strong>Suivi ACCES TRANS</strong> : <a href="{{ route('admin.sales') }}" class="{{ $link }}">Ventes</a>, <a href="{{ route('admin.operations') }}" class="{{ $link }}">Supervision en direct</a>, <a href="{{ route('admin.passes') }}" class="{{ $link }}">Pass &amp; ventes</a>, <a href="{{ route('admin.payouts') }}" class="{{ $link }}">Reversements</a>.</li>
            </ul>
        </x-ui.card>

        {{-- 5. Compagnie opérationnelle --}}
        <x-ui.card id="compagnie" class="scroll-mt-20">
            <h2 class="{{ $h2 }}">5. Rendre une compagnie opérationnelle</h2>
            <p class="{{ $p }}">L'admin peut tout renseigner pour le compte de la compagnie : dans <a href="{{ route('admin.companies') }}" class="{{ $link }}">Compagnies</a>, menu <strong>⋯</strong> de la compagnie. La compagnie peut aussi le faire elle-même depuis son espace. Les liens directs vers chaque élément manquant sont dans la <a href="#compagnies" class="{{ $link }}">section 6</a>.</p>
            <ol class="{{ $olist }}">
                <li><strong>Fiche et contrat</strong> (bouton Modifier) : raison sociale, contact, référence et date du contrat, commission par défaut, compte de reversement (virement ou Mobile Money).</li>
                <li><strong>Administrateur</strong> (⋯ › Créer l'administrateur) : il reçoit un mot de passe initial, active sa double authentification, puis crée les comptes de ses directions (générale, commerciale, exploitation, qualité).</li>
                <li><strong>Lignes de bus par défaut</strong> (⋯ › Lignes de bus par défaut) : dans chaque commune, un ou plusieurs lieux d'embarquement habituels, chacun vers une destination (un lieu ou tous les lieux), avec son nombre de bus par offre. Plus les <strong>places par bus</strong> de chaque offre ({{ \App\Models\Company::DEFAULT_SEATS_PER_BUS }} par défaut). Sans ligne vers le lieu d'un événement, il n'est pas accepté d'office.</li>
                <li><strong>Dépôts</strong> (⋯ › Dépôts) : où stationnent les bus, avec leur position ; sert à proposer le bus de réserve le plus proche en cas de panne.</li>
                <li><strong>Flotte</strong> (⋯ › Flotte de bus) : numéro, immatriculation, places, gamme (Standard, Premium, Gold), type, équipements, statut, dépôt. Saisie un par un ou par import Excel. Sert aux affectations et au contrôle des bus demandés.</li>
                <li><strong>Chauffeurs &amp; convoyeurs</strong> (⋯ › Chauffeurs &amp; convoyeurs) : convoyeurs et techniciens se connectent à l'app pro avec leur seul numéro de téléphone : un code leur est envoyé par SMS à chaque connexion, sans mot de passe. À l'enregistrement, ils reçoivent un SMS d'invitation (bouton « Renvoyer l'invitation » ensuite). Import Excel possible.</li>
                <li><strong>App convoyeur web</strong> (adresse <code>/pro</code>, à ouvrir dans Chrome sur le téléphone et à « Ajouter à l'écran d'accueil ») : mêmes identifiants que l'app mobile ; missions du jour, étapes du trajet, scan des Pass à la caméra ou par le code, panne. Fonctionne sans réseau une fois les missions chargées (les scans partent au retour du réseau). Garder la page ouverte pendant le trajet pour le suivi GPS.</li>
                <li><strong>Équipes du service technique</strong> (⋯ › Équipes service technique) : code, type, techniciens membres, dépôt ; elles interviennent sur les pannes.</li>
                <li><strong>PDA &amp; terminaux</strong> (⋯ › PDA &amp; terminaux) : numéro de série, libellé, attribution à un convoyeur ; utilisés pour scanner les Pass à l'embarquement.</li>
            </ol>
        </x-ui.card>

        {{-- 6. État des compagnies --}}
        <x-ui.card id="compagnies" class="scroll-mt-20">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="{{ $h2 }}">6. État des compagnies</h2>
                    <p class="{{ $p }}">Ce qui est en place et ce qui manque, compagnie par compagnie. Chaque lien ouvre l'écran où compléter l'élément.</p>
                </div>
                @if ($companyId !== null)
                    <x-ui.button variant="secondary" size="sm" type="button" wire:click="$set('companyId', null)">Toutes les compagnies</x-ui.button>
                @endif
            </div>

            <div class="mt-4 space-y-4">
                @forelse ($companies as $row)
                    @php($missing = collect($row['checks'])->reject(fn ($check) => $check['ok'])->count())
                    <div wire:key="readiness-company-{{ $row['company']->id }}" class="rounded-[var(--radius-card)] ring-1 ring-hairline">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-hairline px-4 py-3">
                            <p class="font-semibold">{{ $row['company']->name }}</p>
                            <x-ui.badge :tone="$missing === 0 ? 'success' : 'warning'">{{ $missing === 0 ? 'Opérationnelle' : $missing.' élément(s) à compléter' }}</x-ui.badge>
                        </div>
                        <ul class="divide-y divide-hairline">
                            @foreach ($row['checks'] as $check)
                                <li wire:key="readiness-{{ $row['company']->id }}-{{ $check['key'] }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2.5">
                                    <div class="flex min-w-0 items-start gap-2.5">
                                        <x-ui.icon :name="$check['ok'] ? 'check-circle' : 'exclamation'" @class(['mt-0.5 size-4 shrink-0', 'text-success' => $check['ok'], 'text-warning' => ! $check['ok']]) />
                                        <div class="min-w-0">
                                            <p class="text-[14px] font-medium">{{ $check['label'] }}</p>
                                            <p class="text-[13px] text-ink-secondary">{{ $check['detail'] }}</p>
                                        </div>
                                    </div>
                                    @can('companies.manage')
                                        <a href="{{ $check['url'] }}" class="text-[13px] {{ $link }}">{{ $check['ok'] ? 'Voir' : $check['action'] }}</a>
                                    @endcan
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <p class="text-[14px] text-ink-secondary">Aucune compagnie active. <a href="{{ route('admin.companies') }}" class="{{ $link }}">Ajouter une compagnie</a></p>
                @endforelse
            </div>
        </x-ui.card>

        {{-- 7. Événements en préparation --}}
        <x-ui.card id="evenements" class="scroll-mt-20">
            <h2 class="{{ $h2 }}">7. Événements en cours de préparation ou en vente</h2>
            <p class="{{ $p }}">La liste de contrôle de chaque événement à venir. Chaque point manquant mène à l'étape où le corriger.</p>

            <div class="mt-4 space-y-4">
                @forelse ($events as $row)
                    @php($problems = collect($row['checks'])->reject(fn ($check) => $check['ok']))
                    <div wire:key="readiness-event-{{ $row['event']->id }}" class="rounded-[var(--radius-card)] ring-1 ring-hairline">
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 @if ($problems->isNotEmpty()) border-b border-hairline @endif">
                            <div class="min-w-0">
                                <a href="{{ route('admin.events.edit', ['event' => $row['event']]) }}" class="font-semibold hover:underline">{{ $row['event']->name }}</a>
                                <p class="text-[13px] text-ink-secondary">{{ $row['event']->venue->name }} · {{ $row['event']->starts_at->translatedFormat('j F Y, H\hi') }} · {{ $row['event']->company->name }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <x-ui.badge :tone="$row['event']->status->tone()">{{ $row['event']->status->label() }}</x-ui.badge>
                                @if ($problems->isEmpty())
                                    <x-ui.badge tone="success">Complet</x-ui.badge>
                                @endif
                            </div>
                        </div>
                        @if ($problems->isNotEmpty())
                            <ul class="divide-y divide-hairline">
                                @foreach ($problems as $key => $check)
                                    <li wire:key="event-{{ $row['event']->id }}-{{ $key }}" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-4 py-2.5">
                                        <div class="flex min-w-0 items-start gap-2.5">
                                            <x-ui.icon name="exclamation" class="mt-0.5 size-4 shrink-0 text-warning" />
                                            <div class="min-w-0">
                                                <p class="text-[14px] font-medium">{{ $check['label'] }}</p>
                                                @foreach ($check['problems'] as $problem)
                                                    <p wire:key="event-{{ $row['event']->id }}-{{ $key }}-{{ $loop->index }}" class="text-[13px] text-ink-secondary">{{ $problem }}</p>
                                                @endforeach
                                            </div>
                                        </div>
                                        @isset($checkSteps[$key])
                                            <a href="{{ route('admin.events.edit', ['event' => $row['event'], 'etape' => $checkSteps[$key]]) }}" class="text-[13px] {{ $link }}">Corriger (étape {{ $checkSteps[$key] }})</a>
                                        @else
                                            <a href="{{ route('admin.events.edit', ['event' => $row['event']]) }}" class="text-[13px] {{ $link }}">Ouvrir</a>
                                        @endisset
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @empty
                    <p class="text-[14px] text-ink-secondary">Aucun événement à venir. <a href="{{ route('admin.events.create') }}" class="{{ $link }}">Créer un événement</a></p>
                @endforelse
            </div>
        </x-ui.card>
    </div>
</div>
