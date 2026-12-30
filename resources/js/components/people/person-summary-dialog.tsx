import { Link, router, usePage } from '@inertiajs/react';
import {
    BookOpen,
    CalendarDays,
    Copy,
    ExternalLink,
    GitBranch,
    ListOrdered,
    MapPin,
    LoaderCircle,
    Pencil,
    UserPlus,
    UserRound,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { familyTreePerson } from '@/actions/App/Http/Controllers/TaromboController';
import { ChangeMargaDialog } from '@/components/people/change-marga-dialog';
import { MargaSiblingOrderDialog } from '@/components/people/marga-sibling-order-dialog';
import { PersonImage } from '@/components/people/person-image';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { TaromboPerson, TaromboPersonRow } from '@/data/tarombo-tree';
import { rememberTreeReturn } from '@/lib/tree-return';
import contactRequests from '@/routes/contact-requests';
import contacts from '@/routes/contacts';
import familyTrees from '@/routes/family-trees';
import margaBranchEntries from '@/routes/marga-branch-entries';
import peopleRoutes from '@/routes/people';

function SpouseInformation({
    person,
    showParents = false,
    label = 'Pasangan',
}: {
    person: TaromboPerson;
    showParents?: boolean;
    label?: string;
}) {
    return (
        <dl className="grid gap-3 text-sm">
            <div className="grid gap-2">
                <dt className="text-tb-on-surface-variant">{label}</dt>
                <dd className="grid gap-2 font-medium text-tb-on-surface">
                    {(person.spouses ?? []).length > 0 ? (
                        person.spouses?.map((spouse) => (
                            <details
                                key={`${person.id}-${spouse.id}`}
                                open={showParents}
                                className="rounded-lg border border-tb-outline-variant bg-tb-surface-bright px-3 py-2"
                            >
                                <summary className="cursor-pointer text-tb-primary underline decoration-tb-primary/40 underline-offset-2 hover:text-tb-primary-light">
                                    {spouse.name}
                                </summary>
                                <dl className="mt-3 grid gap-2 text-sm">
                                    <div>
                                        <dt className="text-tb-on-surface-variant">
                                            Anak ke ({spouse.name})
                                        </dt>
                                        <dd>
                                            {spouse.birthOrder &&
                                            spouse.birthOrder > 0
                                                ? spouse.birthOrder
                                                : 'Belum dicatat'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-tb-on-surface-variant">
                                            Ayah dari {spouse.name}
                                        </dt>
                                        <dd>
                                            {spouse.fatherName ||
                                                'Belum dicatat'}
                                            {spouse.fatherMarga
                                                ? ` (${spouse.fatherMarga})`
                                                : ''}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-tb-on-surface-variant">
                                            Ibu dari {spouse.name}
                                        </dt>
                                        <dd>
                                            {spouse.motherName ||
                                                'Belum dicatat'}
                                            {spouse.motherMarga
                                                ? ` (${spouse.motherMarga})`
                                                : ''}
                                        </dd>
                                    </div>
                                </dl>
                            </details>
                        ))
                    ) : person.spouse ? (
                        <details
                            key={person.id}
                            open={showParents}
                            className="rounded-lg border border-tb-outline-variant bg-tb-surface-bright px-3 py-2"
                        >
                            <summary className="cursor-pointer text-tb-primary underline underline-offset-2">
                                {person.spouse}
                            </summary>
                            <p className="mt-2 text-tb-on-surface-variant">
                                Anak ke ({person.spouse}): Belum dicatat
                            </p>
                            <p className="mt-2 text-tb-on-surface-variant">
                                Ayah dari {person.spouse}: Belum dicatat
                            </p>
                            <p className="mt-1 text-tb-on-surface-variant">
                                Ibu dari {person.spouse}: Belum dicatat
                            </p>
                        </details>
                    ) : (
                        'Belum dicatat'
                    )}
                </dd>
            </div>
            <div className="flex items-start justify-between gap-4">
                <dt className="text-tb-on-surface-variant">
                    Marga {label.charAt(0).toLowerCase() + label.slice(1)}
                </dt>
                <dd className="grid gap-1 text-right font-medium text-tb-on-surface">
                    {(person.spouses ?? []).length > 0
                        ? person.spouses?.map((spouse) => (
                              <span key={spouse.id}>
                                  {(person.spouses?.length ?? 0) > 1
                                      ? `${spouse.name}: `
                                      : ''}
                                  {spouse.marga || 'Belum dicatat'}
                              </span>
                          ))
                        : person.spouseMarga || 'Belum dicatat'}
                </dd>
            </div>
        </dl>
    );
}

const personDetails = new Map<string, TaromboPersonRow>();
let clearsDetailsOnNavigate = false;

/**
 * An account tree is drawn from light summary rows; load the person's full
 * row (bio, mothers, children, accounts, ...) when their profile opens.
 */
function usePersonDetail(
    person: TaromboPerson | null,
    dialogTreeId?: number | null,
): { person: TaromboPerson | null; loading: boolean } {
    const familyTreeId = person?.detailTreeId ?? dialogTreeId;
    const key =
        person?.summary && familyTreeId != null
            ? `${familyTreeId}:${person.id}`
            : null;
    // Keep the loaded row in state: the React Compiler memoizes render reads,
    // so a value only written to the module cache would never show up.
    const [loaded, setLoaded] = useState<{
        key: string;
        person: TaromboPersonRow | null;
    } | null>(null);

    useEffect(() => {
        if (key === null || familyTreeId == null || person === null) {
            return;
        }

        if (personDetails.has(key)) {
            return;
        }

        const controller = new AbortController();

        fetch(
            familyTreePerson({
                familyTree: familyTreeId,
                person: Number(person.id),
            }).url,
            {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
                credentials: 'same-origin',
            },
        )
            .then((response) =>
                response.ok
                    ? (response.json() as Promise<{
                          person: TaromboPersonRow;
                      }>)
                    : Promise.reject(new Error('Detail tidak dapat dimuat')),
            )
            .then((data) => {
                personDetails.set(key, data.person);

                if (!clearsDetailsOnNavigate) {
                    router.on('navigate', () => personDetails.clear());
                    clearsDetailsOnNavigate = true;
                }

                setLoaded({ key, person: data.person });
            })
            .catch((error: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }

                // Keep showing the summary row; the dialog still works.
                console.error(error);
                setLoaded({ key, person: null });
            });

        return () => controller.abort();
    }, [key, familyTreeId, person]);

    if (person === null || key === null) {
        return { person, loading: false };
    }

    const detail = loaded?.key === key ? loaded.person : personDetails.get(key);

    if (!detail) {
        return { person, loading: loaded?.key !== key };
    }

    return {
        person: {
            ...person,
            ...detail,
            // The tree's own placement wins over the single-person row.
            parentId: person.parentId,
            generation: person.generation,
            summary: false,
        },
        loading: false,
    };
}

function yearOnly(value?: string | null): string {
    if (!value) {
        return 'Belum dicatat';
    }

    return value.match(/\b\d{4}\b/)?.[0] ?? value;
}

export function PersonSummaryDialog({
    person: rowPerson,
    people,
    onClose,
    currentUserId,
    versionTreeId,
    allowBranchEntry = false,
    margaId,
    canReorderSiblings = false,
}: {
    person: TaromboPerson | null;
    people: TaromboPerson[];
    onClose: () => void;
    currentUserId?: number;
    versionTreeId?: number | null;
    allowBranchEntry?: boolean;
    margaId?: number;
    canReorderSiblings?: boolean;
}) {
    const { auth } = usePage().props;
    const { person, loading: detailLoading } = usePersonDetail(
        rowPerson,
        versionTreeId,
    );
    const signedInUserId = currentUserId ?? auth.user?.id;
    const [connectingAccountId, setConnectingAccountId] = useState<
        number | null
    >(null);
    const [changeMargaOpen, setChangeMargaOpen] = useState(false);
    const [siblingOrderDialogOpen, setSiblingOrderDialogOpen] = useState(false);
    const father = person?.parentId
        ? people.find((candidate) => candidate.id === person.parentId)
        : undefined;
    const siblings = person?.parentId
        ? people
              .filter(
                  (candidate) =>
                      candidate.parentId === person.parentId &&
                      (!candidate.gender ||
                          candidate.gender.toUpperCase() === 'L'),
              )
              .sort((a, b) => (a.birthOrder ?? 0) - (b.birthOrder ?? 0))
        : [];
    const fatherName = father?.name ?? person?.fatherName ?? null;
    const fatherMarga = father?.marga ?? person?.fatherMarga ?? null;
    // The father's wives (the "Ibu" entries of the family form) come with the
    // row itself, so they show even when the father is outside this tree.
    const fatherSpouses: TaromboPerson | undefined =
        person && (person.mothers?.length ?? 0) > 0
            ? {
                  ...person,
                  spouses: person.mothers,
                  spouse: null,
                  spouseMarga: null,
              }
            : father;
    const connectableAccounts = (person?.claimedAccounts ?? []).filter(
        (account) =>
            account.id !== currentUserId &&
            account.role !== 'admin' &&
            !account.isContact,
    );
    const canAddBranch =
        person !== null &&
        person.gender !== 'P' &&
        person.canAppendBranch === true &&
        versionTreeId != null &&
        person.treeNodeId != null &&
        (person.childrenNames?.length ?? 0) === 0;
    const canEdit = person?.canEdit !== false;
    const editLockedHint =
        'Data ini bukan dibuat akun anggota dan hanya menyambung ke ayah, jadi tidak dapat diubah.';

    const connect = (accountId: number) => {
        setConnectingAccountId(accountId);

        router.post(
            contactRequests.store().url,
            { recipient_id: accountId },
            {
                preserveScroll: true,
                onSuccess: () => {
                    onClose();
                    router.get(contacts.index().url);
                },
                onFinish: () => setConnectingAccountId(null),
            },
        );
    };

    const copyPersonCode = async () => {
        if (!person?.shareCode) {
            return;
        }

        try {
            await navigator.clipboard.writeText(person.shareCode);
            toast.success(
                'Kode orang berhasil disalin. Kirimkan kode ini lewat pesan.',
            );
        } catch {
            toast.error(
                'Kode tidak dapat disalin. Periksa izin clipboard browser.',
            );
        }
    };

    return (
        <Dialog
            open={person !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setChangeMargaOpen(false);
                    onClose();
                }
            }}
        >
            {person && (
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto border-tb-outline-variant bg-tb-surface-bright sm:max-w-lg">
                    <DialogHeader className="items-center text-center sm:text-center">
                        <div className="flex size-16 items-center justify-center overflow-hidden rounded-2xl border border-tb-outline-variant bg-tb-surface-container text-sm font-bold text-tb-on-surface-variant shadow-sm">
                            <PersonImage
                                src={person.image}
                                name={person.name}
                                className="size-full object-cover"
                            />
                        </div>
                        <div>
                            <DialogTitle className="font-display text-xl text-tb-on-surface">
                                {person.name}
                            </DialogTitle>
                            <DialogDescription className="mt-1 flex items-center justify-center gap-1.5 text-tb-on-surface-variant">
                                {detailLoading && (
                                    <LoaderCircle className="size-3.5 animate-spin" />
                                )}
                                {detailLoading
                                    ? 'Memuat detail anggota keluarga...'
                                    : 'Informasi anggota keluarga'}
                            </DialogDescription>
                        </div>
                    </DialogHeader>

                    <div className="grid gap-4 text-sm">
                        <section className="rounded-xl border border-tb-outline-variant bg-tb-surface-container/50 p-4">
                            <h3 className="mb-3 flex items-center gap-2 font-semibold text-tb-on-surface">
                                <UserRound className="size-4 text-tb-primary" />
                                Informasi Pribadi
                            </h3>
                            <dl className="grid gap-3">
                                <div className="flex items-start justify-between gap-4">
                                    <dt className="text-tb-on-surface-variant">
                                        Input oleh
                                    </dt>
                                    <dd className="text-right font-medium text-tb-on-surface">
                                        {person.createdBy || 'Belum tercatat'}
                                    </dd>
                                </div>
                                <div className="flex items-start justify-between gap-4">
                                    <dt className="flex items-center gap-1.5 text-tb-on-surface-variant">
                                        <CalendarDays className="size-3.5" />
                                        Tahun lahir
                                    </dt>
                                    <dd className="text-right font-medium text-tb-on-surface">
                                        {yearOnly(person.birthYear)}
                                    </dd>
                                </div>
                                <div className="flex items-start justify-between gap-4">
                                    <dt className="text-tb-on-surface-variant">
                                        Marga
                                    </dt>
                                    <dd className="flex min-w-0 flex-wrap items-center justify-end gap-2 text-right font-medium text-tb-on-surface">
                                        <span>
                                            {person.marga || 'Belum dicatat'}
                                        </span>
                                        {signedInUserId &&
                                            canEdit &&
                                            Number(person.id) > 0 && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setChangeMargaOpen(true)
                                                    }
                                                >
                                                    <Pencil className="size-3.5" />
                                                    Ganti Marga
                                                </Button>
                                            )}
                                    </dd>
                                </div>
                                <div>
                                    <details key={person.id} className="group">
                                        <summary className="cursor-pointer font-medium text-tb-primary underline decoration-tb-primary/40 underline-offset-2 hover:text-tb-primary-light">
                                            Data Pasangan
                                        </summary>
                                        <div className="mt-3 rounded-lg border border-tb-outline-variant bg-tb-surface-bright p-3">
                                            <SpouseInformation
                                                person={person}
                                            />
                                        </div>
                                    </details>
                                </div>
                                {person.alias && (
                                    <div className="flex items-start justify-between gap-4">
                                        <dt className="text-tb-on-surface-variant">
                                            Alias
                                        </dt>
                                        <dd className="text-right font-medium text-tb-on-surface">
                                            {person.alias}
                                        </dd>
                                    </div>
                                )}
                                {person.location &&
                                    Object.values(person.location).some(
                                        Boolean,
                                    ) && (
                                        <div className="flex items-start justify-between gap-4">
                                            <dt className="flex items-center gap-1.5 text-tb-on-surface-variant">
                                                <MapPin className="size-3.5" />
                                                Lokasi
                                            </dt>
                                            <dd className="max-w-[65%] text-right font-medium text-tb-on-surface">
                                                {[
                                                    person.location.village,
                                                    person.location.district,
                                                    person.location.regency,
                                                    person.location.province,
                                                ]
                                                    .filter(Boolean)
                                                    .join(', ')}
                                            </dd>
                                        </div>
                                    )}
                            </dl>
                        </section>

                        <section className="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4 dark:border-emerald-800 dark:bg-emerald-950/20">
                            <h3 className="flex items-center gap-2 font-semibold text-emerald-800 dark:text-emerald-300">
                                <UserPlus className="size-4" /> Terhubung
                            </h3>
                            {(person.claimedAccounts?.length ?? 0) > 0 ? (
                                <>
                                    <p className="mt-1 text-sm text-tb-on-surface-variant">
                                        Nama ini sudah diklaim oleh akun Tarombo
                                        Batak.
                                    </p>
                                    <div className="mt-3 grid gap-2">
                                        {person.claimedAccounts?.map(
                                            (account) => {
                                                const canConnect =
                                                    connectableAccounts.some(
                                                        (candidate) =>
                                                            candidate.id ===
                                                            account.id,
                                                    );

                                                return (
                                                    <div
                                                        key={account.id}
                                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200/80 bg-tb-surface-bright px-3 py-2 dark:border-emerald-900"
                                                    >
                                                        <div className="flex min-w-0 items-center gap-2">
                                                            <span
                                                                aria-hidden
                                                                className={`size-2 shrink-0 rounded-full ${account.isContact ? 'bg-emerald-500' : 'bg-tb-outline'}`}
                                                            />
                                                            <span className="truncate text-sm font-medium text-tb-on-surface">
                                                                {account.name}
                                                            </span>
                                                            <span
                                                                className={`text-xs font-medium ${account.isContact ? 'text-emerald-700 dark:text-emerald-300' : 'text-tb-outline'}`}
                                                            >
                                                                {account.isContact
                                                                    ? 'Connected'
                                                                    : 'Not Connected'}
                                                            </span>
                                                        </div>
                                                        {canConnect && (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                onClick={() =>
                                                                    connect(
                                                                        account.id,
                                                                    )
                                                                }
                                                                disabled={
                                                                    connectingAccountId !==
                                                                    null
                                                                }
                                                                className="bg-emerald-700 text-white hover:bg-emerald-800"
                                                            >
                                                                {connectingAccountId ===
                                                                account.id ? (
                                                                    <LoaderCircle className="size-4 animate-spin" />
                                                                ) : (
                                                                    <UserPlus className="size-4" />
                                                                )}
                                                                Connect
                                                            </Button>
                                                        )}
                                                    </div>
                                                );
                                            },
                                        )}
                                    </div>
                                </>
                            ) : (
                                <div className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-emerald-200/80 bg-tb-surface-bright px-3 py-2 dark:border-emerald-900">
                                    <div className="flex items-center gap-2">
                                        <span
                                            aria-hidden
                                            className="size-2 rounded-full bg-tb-outline"
                                        />
                                        <span className="text-sm font-medium text-tb-outline">
                                            Not Connected
                                        </span>
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={() =>
                                            router.get(contacts.index().url)
                                        }
                                        className="bg-emerald-700 text-white hover:bg-emerald-800"
                                    >
                                        <UserPlus className="size-4" /> Connect
                                    </Button>
                                </div>
                            )}
                        </section>

                        {person.bio && (
                            <section className="rounded-xl border border-tb-outline-variant bg-tb-surface-container/50 p-4">
                                <h3 className="mb-2 font-semibold text-tb-on-surface">
                                    Biografi
                                </h3>
                                <p className="leading-relaxed whitespace-pre-line text-tb-on-surface-variant">
                                    {person.bio}
                                </p>
                            </section>
                        )}

                        <section className="rounded-xl border border-tb-outline-variant bg-tb-surface-container/50 p-4">
                            <h3 className="mb-3 flex items-center gap-2 font-semibold text-tb-on-surface">
                                <GitBranch className="size-4 text-tb-primary" />
                                Hubungan Keluarga
                            </h3>
                            <dl className="grid gap-3">
                                <div className="flex items-start justify-between gap-4">
                                    <dt className="text-tb-on-surface-variant">
                                        Ayah
                                    </dt>
                                    <dd className="text-right font-medium text-tb-on-surface">
                                        {fatherName
                                            ? `${fatherName}${fatherMarga ? ` (${fatherMarga})` : ''}`
                                            : 'Belum dicatat'}
                                    </dd>
                                </div>
                                <div>
                                    {fatherSpouses ? (
                                        <SpouseInformation
                                            person={fatherSpouses}
                                            label="Pasangan Ayah"
                                            showParents
                                        />
                                    ) : (
                                        <div className="flex items-start justify-between gap-4">
                                            <dt className="text-tb-on-surface-variant">
                                                Pasangan Ayah
                                            </dt>
                                            <dd className="text-right font-medium text-tb-on-surface">
                                                Belum dicatat
                                            </dd>
                                        </div>
                                    )}
                                </div>
                            </dl>
                        </section>

                        <section
                            id="related-stories"
                            className="rounded-xl border border-tb-outline-variant bg-tb-surface-container/50 p-4"
                        >
                            <div className="mb-3 flex items-center justify-between gap-3">
                                <h3 className="flex items-center gap-2 font-semibold text-tb-on-surface">
                                    <BookOpen className="size-4 text-tb-primary" />
                                    Sejarah/Cerita Terkait
                                </h3>
                                {canEdit ? (
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={`${peopleRoutes.edit({ person: Number(person.id) }).url}#related-stories`}
                                        >
                                            Tambah Link
                                        </Link>
                                    </Button>
                                ) : (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled
                                        title={editLockedHint}
                                    >
                                        Tambah Link
                                    </Button>
                                )}
                            </div>
                            {person.relatedStories &&
                            person.relatedStories.length > 0 ? (
                                <ol className="grid gap-2">
                                    {person.relatedStories.map(
                                        (story, index) => (
                                            <li
                                                key={`${story.url}-${index}`}
                                                className="rounded-lg border border-tb-outline-variant bg-tb-surface-bright"
                                            >
                                                <a
                                                    href={story.url}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="flex items-center justify-between gap-3 px-3 py-2.5 text-tb-primary transition-colors hover:bg-tb-primary/5 hover:underline"
                                                >
                                                    <span className="min-w-0">
                                                        <span className="mr-2 text-xs font-semibold text-tb-on-surface-variant">
                                                            {index + 1}.
                                                        </span>
                                                        <span className="font-medium">
                                                            {story.title}
                                                        </span>
                                                    </span>
                                                    <ExternalLink className="size-4 shrink-0" />
                                                </a>
                                            </li>
                                        ),
                                    )}
                                </ol>
                            ) : (
                                <p className="text-tb-on-surface-variant">
                                    Belum ada link sejarah atau cerita.
                                </p>
                            )}
                            <p className="mt-3 text-xs text-tb-on-surface-variant">
                                Sumber:{' '}
                                <span className="font-medium text-tb-on-surface">
                                    Link ke website lain
                                </span>
                            </p>
                        </section>
                    </div>

                    <div className="space-y-1 text-xs text-tb-on-surface-variant">
                        <p>
                            Input oleh:{' '}
                            <span className="font-medium text-tb-on-surface">
                                {person.createdBy || 'Belum tercatat'}
                            </span>
                            {person.createdAt && (
                                <span className="ml-1">
                                    · {person.createdAt}
                                </span>
                            )}
                        </p>
                        <p>
                            Editor terakhir:{' '}
                            <span className="font-medium text-tb-on-surface">
                                {person.lastEditedBy || 'Belum tercatat'}
                            </span>
                            {person.lastEditedBy && person.lastEditedAt && (
                                <span className="ml-1">
                                    · {person.lastEditedAt}
                                </span>
                            )}
                        </p>
                    </div>

                    <DialogFooter className="gap-2 sm:justify-between">
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Tutup
                            </Button>
                        </DialogClose>
                        <div className="flex flex-wrap justify-end gap-2">
                            {person.shareCode && person.canCopyCode && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={copyPersonCode}
                                >
                                    <Copy className="size-4" />
                                    Kopi Kode
                                </Button>
                            )}
                            {canAddBranch && (
                                <Button
                                    type="button"
                                    onClick={() =>
                                        router.visit(
                                            familyTrees.people.create(
                                                {
                                                    familyTree:
                                                        Number(versionTreeId),
                                                },
                                                {
                                                    query: {
                                                        father_person_id:
                                                            Number(person.id),
                                                    },
                                                },
                                            ).url,
                                        )
                                    }
                                >
                                    <UserPlus className="size-4" /> Tambah
                                    Anggota Ranting
                                </Button>
                            )}
                            {canReorderSiblings &&
                                (margaId !== undefined ||
                                    (versionTreeId != null &&
                                        father?.treeNodeId != null &&
                                        siblings.every(
                                            (sibling) =>
                                                sibling.treeNodeId != null,
                                        ))) &&
                                person.parentId &&
                                father &&
                                siblings.length > 1 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            setSiblingOrderDialogOpen(true)
                                        }
                                    >
                                        <ListOrdered className="size-4" />
                                        Atur Urutan Abang–Adik
                                    </Button>
                                )}
                            <Button asChild variant="outline">
                                <Link
                                    href={peopleRoutes.show(
                                        {
                                            person: Number(person.id),
                                        },
                                        {
                                            query: versionTreeId
                                                ? {
                                                      version_tree:
                                                          versionTreeId,
                                                  }
                                                : {},
                                        },
                                    )}
                                >
                                    Lihat Detail
                                </Link>
                            </Button>
                            {allowBranchEntry &&
                                person.canAppendBranch === true &&
                                person.gender !== 'P' && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                margaBranchEntries.store({
                                                    person: Number(person.id),
                                                }).url,
                                            )
                                        }
                                    >
                                        <UserPlus className="size-4" />
                                        Tambah Anggota Ranting
                                    </Button>
                                )}
                            {canEdit ? (
                                <Button asChild>
                                    <Link
                                        href={peopleRoutes.edit(
                                            {
                                                person: Number(person.id),
                                            },
                                            {
                                                query: versionTreeId
                                                    ? {
                                                          version_tree:
                                                              versionTreeId,
                                                      }
                                                    : {},
                                            },
                                        )}
                                        onClick={() =>
                                            rememberTreeReturn(person.id)
                                        }
                                    >
                                        <Pencil className="size-4" />
                                        Edit
                                    </Link>
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    disabled
                                    title={editLockedHint}
                                >
                                    <Pencil className="size-4" />
                                    Edit
                                </Button>
                            )}
                        </div>
                    </DialogFooter>
                </DialogContent>
            )}
            {person && changeMargaOpen && (
                <ChangeMargaDialog
                    key={person.id}
                    person={person}
                    onClose={() => setChangeMargaOpen(false)}
                    onSaved={() => {
                        setChangeMargaOpen(false);
                        onClose();
                    }}
                />
            )}
            {person &&
                (margaId !== undefined ||
                    (versionTreeId != null &&
                        father?.treeNodeId != null &&
                        siblings.every(
                            (sibling) => sibling.treeNodeId != null,
                        ))) &&
                father &&
                canReorderSiblings && (
                    <MargaSiblingOrderDialog
                        key={`${person.id}-${siblingOrderDialogOpen ? 'open' : 'closed'}`}
                        open={siblingOrderDialogOpen}
                        onOpenChange={setSiblingOrderDialogOpen}
                        margaId={margaId}
                        familyTreeId={
                            margaId === undefined && versionTreeId != null
                                ? versionTreeId
                                : undefined
                        }
                        father={{
                            id: Number(father.id),
                            nodeId: father.treeNodeId,
                            name: father.name,
                        }}
                        siblings={siblings}
                    />
                )}
        </Dialog>
    );
}
