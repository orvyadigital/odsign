import ODSignCore
import SwiftUI
import UIKit

/// Links curtos (o item da gaveta; docs/modulos/links-curtos.md): encurtar um endereço, com o final sorteado ou escolhido, e a lista da
/// conta, com copiar, compartilhar, trocar o destino e excluir. As frases do que a conta pode criar vêm prontas do servidor.
struct ShortLinksView: View {
    @Environment(AppModel.self) private var app
    @State private var list = PagedList<ShortLink, String>()
    @State private var search = ""
    @State private var error: String?
    @State private var standing: ShortLinkStanding?
    @State private var created: ShortLink?
    @State private var editing: ShortLink?

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                PageHeader("Links curtos", description: "Encurte qualquer endereço com o \(standing?.domain ?? "ods.li"). Quem abre o link vai direto para o destino.")
                if let standing, standing.canCreate {
                    ShortLinkForm(standing: standing, created: created) { link in
                        created = link
                        Task { await load() }
                    }
                }
                SearchPill(text: $search, prompt: "Pesquisar links", identifier: "links-search")
                if let error {
                    Callout(error, actionTitle: "Tentar de novo") {
                        Task { await load() }
                    }
                }
                if list.items.contains(where: { $0.situation == "paused" }) {
                    Callout("Os links pausados não abrem no momento. Fale com o administrador da conta.", tone: .warning)
                }
                links
            }
            .padding(.horizontal, Theme.pageMargin)
            .padding(.top, 8)
            .padding(.bottom, 32)
        }
        .scrollDismissesKeyboard(.interactively)
        .refreshable { await load() }
        .task(id: search) {
            if !search.isEmpty {
                try? await Task.sleep(nanoseconds: 350_000_000)
                if Task.isCancelled { return }
            }
            await load()
        }
        .sheet(item: $editing) { link in
            ShortLinkTargetView(link: link) { saved, message in
                if let index = list.items.firstIndex(where: { $0.id == saved.id }) {
                    list.items[index] = saved
                }
                app.show(message: message ?? "Destino trocado.")
            }
            .environment(app)
        }
        .workspacePage()
    }

    @ViewBuilder
    private var links: some View {
        if list.isEmpty {
            ContentCard {
                if search.isEmpty {
                    EmptyState(symbol: "link", title: "Nenhum link curto", message: "Os links que a conta criar aparecem aqui, para copiar de novo ou excluir.")
                } else {
                    EmptyState(symbol: "magnifyingglass", title: "Nenhum link encontrado", message: "Tente outra parte do link ou do destino.")
                }
            }
        } else if list.items.isEmpty {
            if error == nil {
                LoadingView()
            }
        } else {
            ContentCard(padded: false) {
                LazyVStack(spacing: 0) {
                    ForEach(Array(list.items.enumerated()), id: \.element.id) { index, link in
                        if index > 0 {
                            RowDivider(leading: 16)
                        }
                        ShortLinkRow(link: link) {
                            copy(link)
                        } edit: {
                            editing = link
                        } delete: {
                            confirmDelete(link)
                        }
                        .onAppear {
                            if link.id == list.items.last?.id {
                                Task { await loadMore() }
                            }
                        }
                    }
                }
            }
            if list.loadingMore {
                ProgressView()
                    .tint(Theme.accent)
                    .frame(maxWidth: .infinity)
            }
        }
    }

    private func copy(_ link: ShortLink) {
        UIPasteboard.general.string = link.link
        app.show(message: "Link copiado.")
    }

    private func confirmDelete(_ link: ShortLink) {
        app.dialog = DialogRequest(title: "Excluir o link curto?", message: "\(link.label) deixa de abrir na hora. Não dá para desfazer.", confirmTitle: "Excluir", destructive: true) {
            Task { await delete(link) }
        }
    }

    private func delete(_ link: ShortLink) async {
        do {
            let message = try await app.api.deleteShortLink(id: link.id)
            withAnimation {
                list.items.removeAll { $0.id == link.id }
            }
            if created?.id == link.id {
                created = nil
            }
            app.show(message: message)
            await loadStanding()
        } catch {
            app.show(error)
        }
    }

    /// Sem resposta, o formulário não aparece; a falha de conexão já é a da lista, com o Tentar de novo.
    private func loadStanding() async {
        if let fresh = try? await app.api.shortLinkStanding() {
            standing = fresh
        }
    }

    private func load() async {
        let search = search
        list.want(search)
        if !list.answered {
            error = nil
        }
        do {
            let page = try await app.api.shortLinks(search: search)
            if Task.isCancelled { return }
            list.first(search, page.slice)
            if list.wanted == search {
                error = nil
            }
            await loadStanding()
        } catch is CancellationError {
            // Outra busca começou antes desta terminar.
        } catch {
            let text = app.message(for: error)
            if list.fail(search) {
                self.error = text
            }
        }
    }

    /// A página seguinte da busca que está na tela (a que chega depois de trocar a busca é descartada).
    private func loadMore() async {
        guard let search = list.wanted, let cursor = list.nextToAsk, let page = Int(cursor) else { return }
        list.ask(cursor)
        do {
            list.more(search, cursor, try await app.api.shortLinks(search: search, page: page).slice)
        } catch {
            list.fail(search)
        }
    }
}

/// O endereço, a opção de escolher o final, conferido enquanto a pessoa digita, e o link pronto para copiar.
private struct ShortLinkForm: View {
    @Environment(AppModel.self) private var app
    let standing: ShortLinkStanding
    let created: ShortLink?
    let onCreate: (ShortLink) -> Void
    @State private var url = ""
    @State private var ending = ""
    @State private var wantsEnding = false
    @State private var check: ShortLinkEnding?
    @State private var errors = FieldErrors()
    @State private var sending = false

    /// Com os links do mês no fim, só dá para criar escolhendo o final; sem final disponível, a opção nem aparece.
    private var choosing: Bool { standing.onlyCustom || (wantsEnding && standing.refusal.custom == nil) }

    var body: some View {
        ContentCard {
            VStack(alignment: .leading, spacing: 16) {
                if let message = errors.general {
                    Callout(message)
                }
                if standing.isClosed {
                    Callout(standing.refusal.link ?? "", tone: .warning)
                } else {
                    fields
                }
                if let created {
                    ready(created)
                }
                if !standing.summary.isEmpty {
                    Text(standing.summary)
                        .font(.caption)
                        .foregroundStyle(Theme.onSurfaceVariant)
                }
            }
        }
        .task(id: choosing ? ending : "") { await checkEnding() }
    }

    @ViewBuilder
    private var fields: some View {
        if standing.onlyCustom, let refusal = standing.refusal.link {
            Callout("\(refusal) Ainda dá para criar um com final personalizado.", tone: .info)
        }
        OutlinedField("Endereço", text: $url, error: errors["url"], keyboard: .URL, content: .URL, capitalization: .never, identifier: "link-url")
        if standing.refusal.link == nil && standing.refusal.custom == nil {
            SwitchRow("Escolher o final do link", detail: standing.customNote, isOn: $wantsEnding, identifier: "link-custom")
                .padding(.horizontal, -16)
        } else if standing.refusal.custom != nil, let note = standing.customNote {
            Text(note)
                .font(.caption)
                .foregroundStyle(Theme.onSurfaceVariant)
        }
        if choosing {
            OutlinedField("Final do link", text: $ending, supporting: endingHelp, error: errors["ending"] ?? check?.problem, capitalization: .never, identifier: "link-ending")
                .autocorrectionDisabled()
        }
        Button {
            Task { await create() }
        } label: {
            ButtonLabel("Gerar link curto", loading: sending)
        }
        .pill(.filled, fullWidth: true)
        .disabled(sending)
        .accessibilityIdentifier("link-create")
    }

    private var endingHelp: String {
        if let free = check?.ending {
            return "\(standing.domain)/\(free) está disponível."
        }
        return "Letras, números e hífen, de 3 a 40."
    }

    private func ready(_ link: ShortLink) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Link pronto")
                .font(.caption.weight(.medium))
                .foregroundStyle(Theme.onSurfaceVariant)
            Text(link.label)
                .font(.body.weight(.medium))
                .foregroundStyle(Theme.onSurface)
                .textSelection(.enabled)
                .accessibilityIdentifier("link-created")
            HStack(spacing: 8) {
                Button {
                    UIPasteboard.general.string = link.link
                    app.show(message: "Link copiado.")
                } label: {
                    ButtonLabel("Copiar", symbol: "doc.on.doc")
                }
                .pill(.filled, compact: true)
                .accessibilityIdentifier("link-copy")
                ShareLink(item: link.link) {
                    ButtonLabel("Compartilhar", symbol: "square.and.arrow.up")
                }
                .pill(.text, compact: true)
            }
        }
    }

    /// O final está livre? Confere a partir da terceira letra; ao criar, o servidor confere de novo.
    private func checkEnding() async {
        check = nil
        guard choosing, ending.trimmingCharacters(in: .whitespaces).count >= 3 else { return }
        try? await Task.sleep(nanoseconds: 350_000_000)
        if Task.isCancelled { return }
        let answer = try? await app.api.shortLinkEnding(ending)
        if !Task.isCancelled {
            check = answer
        }
    }

    private func create() async {
        guard !sending else { return }
        errors = FieldErrors()
        if url.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
            errors.values["url"] = "Cole aqui o endereço."
        }
        if choosing && ending.trimmingCharacters(in: .whitespaces).isEmpty {
            errors.values["ending"] = "Escolha o final do link."
        }
        guard errors.values.isEmpty else { return }
        sending = true
        defer { sending = false }
        do {
            let result = try await app.api.createShortLink(url: url, ending: choosing ? ending : nil)
            url = ""
            ending = ""
            wantsEnding = false
            app.show(message: result.message ?? "Link curto criado.")
            onCreate(result.data)
        } catch {
            app.message(for: error)
            errors = FieldErrors(error)
        }
    }
}

/// Linha do link: o endereço curto, o destino, a situação e o ⋮. O toque copia.
private struct ShortLinkRow: View {
    @Environment(\.openURL) private var openURL
    let link: ShortLink
    let copy: () -> Void
    let edit: () -> Void
    let delete: () -> Void

    var body: some View {
        HStack(spacing: 0) {
            Button(action: copy) {
                HStack(spacing: 12) {
                    VStack(alignment: .leading, spacing: 2) {
                        Text(link.label)
                            .font(.subheadline.weight(.medium))
                            .foregroundStyle(Theme.onSurface)
                            .lineLimit(1)
                        Text(link.shownTarget)
                            .font(.caption)
                            .foregroundStyle(Theme.onSurfaceVariant)
                            .lineLimit(1)
                    }
                    .frame(maxWidth: .infinity, alignment: .leading)
                    if link.situation == "paused" {
                        StatusChip(text: "Pausado", tone: .warning)
                    } else if link.situation == "blocked" {
                        StatusChip(text: "Bloqueado", tone: .danger)
                    }
                }
                .padding(.leading, 16)
                .padding(.vertical, 12)
                .contentShape(Rectangle())
            }
            .buttonStyle(RowButtonStyle())
            .accessibilityHint("Copia o link")
            .accessibilityIdentifier("link-\(link.id)")
            Menu {
                Button(action: copy) {
                    Label("Copiar", systemImage: "doc.on.doc")
                }
                ShareLink(item: link.link) {
                    Label("Compartilhar", systemImage: "square.and.arrow.up")
                }
                Button {
                    if let url = URL(string: link.link) {
                        openURL(url)
                    }
                } label: {
                    Label("Abrir", systemImage: "arrow.up.right.square")
                }
                if link.canEdit {
                    Button(action: edit) {
                        Label("Trocar destino", systemImage: "pencil")
                    }
                }
                if link.manages {
                    Button(role: .destructive, action: delete) {
                        Label("Excluir", systemImage: "trash")
                    }
                }
            } label: {
                Image(systemName: "ellipsis")
                    .font(.system(size: 17, weight: .medium))
                    .foregroundStyle(Theme.onSurfaceVariant)
                    .frame(width: 48, height: 48)
                    .contentShape(Rectangle())
            }
            .accessibilityLabel("Mais ações de \(link.label)")
            .padding(.trailing, 4)
        }
    }
}

/// Trocar o destino do final personalizado, numa folha.
private struct ShortLinkTargetView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    let link: ShortLink
    let onSave: (ShortLink, String?) -> Void
    @State private var url: String
    @State private var errors = FieldErrors()
    @State private var saving = false

    init(link: ShortLink, onSave: @escaping (ShortLink, String?) -> Void) {
        self.link = link
        self.onSave = onSave
        _url = State(initialValue: link.url)
    }

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 16) {
                    if let message = errors.general {
                        Callout(message)
                    }
                    Text("Quem abrir \(link.label) passa a ir para o novo endereço na hora.")
                        .font(.subheadline)
                        .foregroundStyle(Theme.onSurfaceVariant)
                    OutlinedField("Endereço", text: $url, error: errors["url"], keyboard: .URL, content: .URL, capitalization: .never, identifier: "link-target")
                }
                .padding(.horizontal, 24)
                .padding(.top, 8)
                .padding(.bottom, 32)
            }
            .scrollDismissesKeyboard(.interactively)
            .background(Theme.card)
            .navigationTitle("Trocar destino")
            .navigationBarTitleDisplayMode(.inline)
            .toolbarBackground(Theme.card, for: .navigationBar)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button {
                        dismiss()
                    } label: {
                        Image(systemName: "xmark")
                    }
                    .accessibilityLabel("Cancelar")
                }
                ToolbarItem(placement: .confirmationAction) {
                    if saving {
                        ProgressView()
                    } else {
                        Button("Salvar") {
                            Task { await save() }
                        }
                        .fontWeight(.semibold)
                        .accessibilityIdentifier("link-save")
                    }
                }
            }
        }
        .tint(Theme.accent)
        .interactiveDismissDisabled(saving)
        .presentationCornerRadius(Theme.Radius.xl)
        .presentationBackground(Theme.card)
    }

    private func save() async {
        errors = FieldErrors()
        guard !url.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            errors.values["url"] = "Cole aqui o endereço."
            return
        }
        saving = true
        defer { saving = false }
        do {
            let result = try await app.api.retargetShortLink(id: link.id, url: url)
            onSave(result.data, result.message)
            dismiss()
        } catch {
            app.message(for: error)
            errors = FieldErrors(error)
        }
    }
}
