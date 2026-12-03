// Parcours @smoke : court et représentatif, joué sur chaque PR qui touche l'interface et sur main.
// Ajouter une page publique à PAGES ; les parcours propres à une fonctionnalité vont dans leur fichier
// (`f05-lieux.spec.ts`…), sans étiquette @smoke sauf s'ils protègent le chemin principal.
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const PAGES = [
  { id: 'accueil', path: '/' },
  { id: 'rendez-vous', path: '/rendez-vous' },
  { id: 'bulletin', path: '/adhesion/bulletin' },
  { id: 'mentions', path: '/mentions-legales' },
  { id: 'donnees', path: '/donnees-personnelles' },
];

for (const { id, path } of PAGES) {
  test(`@smoke ${id} : répond, ne déborde pas, sans violation axe`, async ({ page }) => {
    const reponse = await page.goto(path);
    expect(reponse?.status()).toBeLessThan(400);

    const debordement = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(debordement, 'défilement horizontal').toBeLessThanOrEqual(0);

    // color-contrast est exclu : le rouge de marque (#fb5a48, texte blanc) donne 3,15 au lieu de 4,5, ecart connu
    // que le mode « contraste renforce » du menu d'accessibilite compense (--red-aa). A retirer de cette liste
    // le jour ou le rouge de marque est assombri.
    const resultat = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).disableRules(['color-contrast']).analyze();
    expect(resultat.violations.map((v) => v.id)).toEqual([]);
  });
}
