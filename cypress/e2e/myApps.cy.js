function checkAppData(config, confirmationScreen=false) {
    let address = config.address.szczecin
    let date = config.carImage.dateHuman
    if (confirmationScreen) {
        address = address.replace(", Szczecin", "")
        date = config.carImage.dateOnConfirmation
    }
    cy.contains(config.detectedPlateId || config.carImage.plateId)
    cy.contains(date)
    cy.contains(address)
    cy.contains(config.user.name)
    cy.contains(config.user.email)
}

describe('Empty my apps', () => {
    before(() => {
        // @ts-ignore
        cy.initDB()
        // @ts-ignore
        cy.login()
    })

    it('gets to my apps screen', () => {
        cy.appMenu('Moje zgłoszenia')
    })

    it('checks my apps screen', () => {
        cy.contains('Nie masz jeszcze ani jednego zgłoszenia.')
    })
})

describe('Application screen validation', () => {
    before(() => {
        // @ts-ignore
        cy.login()
    })

    beforeEach(() => {
        // @ts-ignore
        cy.loadConfig()
    })

    it('checks new application screen', function () {
        // @ts-ignore
        cy.goToNewAppScreen()

        const extensions = Object.entries(this.extensions).filter((e) => !e[1].disabled)
        // ukryte (bez grupy) i wymagające nagrania nie są w formularzu
        const categories = Object.entries(this.categories).filter(c => c[1].title && c[1].groups && !c[1].requiresVideo)

        cy.get('#lokalizacja').should("have.value", this.config.address.address)
        cy.get('#plateId').should('be.empty')
        cy.get('#plateImage').should('be.hidden')
        categories.forEach((category) => {
            const [id, def] = category
            cy.get(`input#${id}`).should('be.enabled')
        })
        
        extensions.forEach((extension) => {
            const id = extension[0]
            cy.get(`input#ex${id}`).click({force: true})
        })
        extensions.forEach((extension) => {
            const id = extension[0]
            cy.get(`input#${id}`).click({force: true})
            cy.get(`input#ex${id} + label`).should('have.class', 'disabled')
        })
        cy.get('input#datetime').should('have.attr', 'readonly')
        cy.get('#address').should(($input) => {
            // @ts-ignore
            const address = JSON.parse($input.val())
            const latlng = `${address.lat},${address.lng}`
            // @ts-ignore
            expect(latlng).to.match(new RegExp(this.config.address.latlng))
        })
    })

    it('checks empty application validation', function () {
        cy.contains('Dalej').click()
        cy.get('.imageContainer').should('have.class', 'error')
        cy.get('#plateId').should('have.class', 'error')
    })
})

describe('Invalid images', () => {
    before(() => {
        // @ts-ignore
        cy.initDB()
        // @ts-ignore
        cy.login()
    })

    beforeEach(() => {
        // @ts-ignore
        cy.loadConfig()
    })

    it('loads invalid images', function () {
        // @ts-ignore
        cy.goToNewAppScreen()
        cy.wait(1000)
        // @ts-ignore
        cy.uploadWrongImages()
    })

    it('checks application page with wrong images uploaded', function () {
        cy.get('.imageContainer').should('not.have.class', 'error')
        cy.contains('Podaj datę i godzinę zgłoszenia')
        cy.contains('Twoje zdjęcie nie ma znaczników geolokacji')

        cy.get('#plateImage').should('be.hidden')
        cy.get('.changeDatetime').should('not.be.visible')
    })
})

describe('Valid images and location', () => {
    before(() => {
        // @ts-ignore
        cy.login()
    })

    beforeEach(() => {
        // @ts-ignore
        cy.loadConfig()
    })

    it('uploads images', function () {
        // @ts-ignore
        cy.uploadOKImages()
        cy.get('input[data-type="geo"]', { timeout: 1000 }).should('not.have.class', 'error').should('not.have.class', 'clock')
        cy.get('.imageContainer').should('not.have.class', 'error')

        cy.get('#comment').should('have.value', '')

        cy.get('#plateId').should('have.value', this.config.carImage.plateId)
        cy.get('#plateImage').should('be.visible')
        cy.get('#plateId').should('not.have.class', 'error')

        cy.get('#comment').should('not.have.class', 'error')

        cy.contains('Data i godzina pobrana ze zdjęcia')
        cy.get('#datetime').should('have.value', this.config.carImage.dateISO)
        cy.get('.changeDatetime').should('be.visible')

        cy.get('#lokalizacja').should("have.value", this.config.address.szczecin)
    })
})

describe('Create application', () => {
    before(() => {
        // @ts-ignore
        cy.initDB()
        // @ts-ignore
        cy.login()
    })

    beforeEach(() => {
        // @ts-ignore
        cy.loadConfig()
    })

    it('creates application', function () {
        const extensions = Object.entries(this.extensions).filter((e) => !e[1].disabled)
        // @ts-ignore
        cy.goToNewAppScreen()
        // @ts-ignore
        cy.uploadOKImages()
        // @ts-ignore
        cy.setAppCategory(this.categories)
        const firstExtension = extensions[0]
        cy.get(`input#ex${firstExtension[0]}`).click({force: true})
        cy.get('input[data-type="geo"]', { timeout: 1000 }).should('not.have.class', 'error').should('not.have.class', 'clock')
        cy.get('#plateId').invoke('val').as('detectedPlateId')
        cy.get('.mpr-navbar-cta.js-new-app-submit', { timeout: 10000 }).click()
        cy.url().should('include', 'app/confirm')
    })

    it('checks confirmation screen', function () {
        const extensions = Object.entries(this.extensions).filter((e) => !e[1].disabled)
        cy.contains('Wystąpił błąd').should('not.exist')
        checkAppData({...this.config, detectedPlateId: this.detectedPlateId}, true)
        const firstExtension = extensions[0]
        cy.contains(firstExtension[1].title)
    })

    it('checks thank you screen', function () {
        // @ts-ignore
        cy.sendApp()
        cy.contains('To twoje pierwsze zgłoszenie')
        cy.contains('UD/4/')
    })

    it('checks application list screen', function () {
        cy.visit('/app/list')
        cy.location('pathname').should('include', '/app/list');
        cy.intercept('GET', '/app/partial/*').as('appDetails')
        cy.get('.application-short:not(.draft):not(.ready):not(.confirmed) h3')
            .should('be.visible').click()
        cy.wait('@appDetails')
    })

    it('checks application screen', function () {
        cy.get('.images-slider a:first').invoke('removeAttr', 'target').click({force: true})
        checkAppData({...this.config, detectedPlateId: this.detectedPlateId})
        cy.contains('Nieaktualne dane?')
        cy.contains('Zapisanie wersji roboczej')
    })
})

describe('Edit application', () => {
    before(() => {
        // @ts-ignore
        cy.login()
    })

    beforeEach(() => {
        // @ts-ignore
        cy.loadConfig()
    })

    it('creates application', function () {
        // @ts-ignore
        cy.goToNewAppScreenWithoutTermsScreen()
        // @ts-ignore
        cy.uploadOKImages()
        // @ts-ignore
        cy.setAppCategory(this.categories)
        cy.get('input[data-type="geo"]', { timeout: 1000 }).should('not.have.class', 'error').should('not.have.class', 'clock')
        cy.get('#plateId').invoke('val').as('detectedPlateId')
        cy.get('.mpr-navbar-cta.js-new-app-submit', { timeout: 10000 }).click()
        cy.url().should('include', 'app/confirm')
    })

    it('checks confirmation screen', function () {
        cy.contains('Wystąpił błąd').should('not.exist')
        checkAppData({...this.config, detectedPlateId: this.detectedPlateId}, true)
    })

    it('checks edit', function() {
        // „Edytuj" na ekranie potwierdzenia zastąpione przyciskiem „Popraw"
        // (desktop: navbarBack, history.back() → formularz w trybie edycji).
        cy.contains('Popraw').click()
        cy.contains('Edytujesz zgłoszenie')
    })

    it('alters application', function() {
        cy.get('#comment').type(this.config.comment)
        cy.get('#witness').click({force: true})
        cy.contains('Droga dla rowerów').click()

        cy.contains('Data i czas zgłoszenia')
        cy.get('#datetime').type(this.config.carImage.dateISOAltered)

        cy.get('#datetime').should('have.value', this.config.carImage.dateISOAltered)
        cy.get('.changeDatetime').should('not.be.visible')
    })

    it('checks altered application', function(){
        cy.get('.mpr-navbar-cta.js-new-app-submit').click()
        cy.url().should('include', 'app/confirm')
        cy.contains('Wystąpił błąd').should('not.exist')

        cy.contains(this.detectedPlateId || this.config.carImage.plateId)
        cy.contains(this.config.carImage.dateHumanAltered2)
        cy.contains(this.config.address.szczecin.replace(", Szczecin", ""))
        cy.contains(this.config.user.name)
        cy.contains(this.config.user.email)

        cy.contains(this.config.comment)
        cy.contains('Nie byłem świadkiem samego momentu parkowania').should('not.exist')
    })

    it('checks thank you screen', function () {
        // @ts-ignore
        cy.sendApp()
        cy.contains('To twoje pierwsze zgłoszenie').should('not.exist')
        cy.contains('UD/4/')
    })

    it('checks application list screen', function () {
        cy.visit('/app/list')
        cy.location('pathname').should('include', '/app/list');
        cy.intercept('GET', '/app/partial/*').as('appDetails')
        cy.get('.application-short:not(.draft):not(.ready):not(.confirmed) h3:first')
            .should('be.visible').click()
        cy.wait('@appDetails')
        cy.contains(this.config.address.szczecin)
        cy.get('#apps-list').find('.application').should('have.length', 2)
    })

    it('checks application screen', function () {
        cy.get('.images-slider a:first').invoke('removeAttr', 'target').click({force: true})
        cy.contains(this.config.carImage.dateHumanAltered)
        cy.contains('Nieaktualne dane?')
        cy.contains('Zapisanie wersji roboczej')
    })
})
